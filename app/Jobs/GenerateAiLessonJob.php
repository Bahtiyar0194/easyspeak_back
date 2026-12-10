<?php

namespace App\Jobs;

use App\Models\AiLessonGeneration;
use App\Models\User;
use App\Services\AiLessonService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Создание урока по утверждённому плану. Идёт в отдельной очереди «ai»
 * (свой worker: php artisan queue:work --queue=ai --timeout=900 --tries=1),
 * чтобы долгие уроки не задерживали Telegram и видео. Без очереди
 * (QUEUE_CONNECTION=sync) — после ответа браузеру, см. start().
 * Ход пишется в ai_lesson_generations, фронт опрашивает статус
 */
class GenerateAiLessonJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'ai';

    public $timeout = 900;

    // Повтор создал бы второй урок — упавшее задание только помечаем
    public $tries = 1;

    protected $generationId;

    public function __construct(int $generationId)
    {
        $this->generationId = $generationId;
        $this->onQueue(self::QUEUE);
    }

    /** Поставить в очередь; без очереди — выполнить после ответа браузеру */
    public static function start(int $generationId): void
    {
        if (config('queue.default') === 'sync') {
            self::dispatchAfterResponse($generationId);
        } else {
            self::dispatch($generationId);
        }
    }

    /**
     * Worker убит или вышел за $timeout — handle() не дошёл до catch.
     * Помечаем генерацию упавшей, иначе методист ждёт вечно
     */
    public function failed(\Throwable $e): void
    {
        $generation = AiLessonGeneration::find($this->generationId);
        if (!$generation || in_array($generation->status, ['done', 'failed'], true)) {
            return;
        }

        \Log::error('AI lesson job failed', ['id' => $generation->generation_id, 'error' => $e->getMessage()]);
        $generation->status = 'failed';
        $generation->error = mb_substr($e->getMessage(), 0, 1000);
        $generation->save();

        $this->notify($generation);
    }

    /** Метка «окно создания открыто» (её ставит опрос статуса) */
    public static function watchKey(string $uuid): string
    {
        return 'ai_lesson_watch:' . $uuid;
    }

    public function handle(AiLessonService $service)
    {
        @set_time_limit(0);
        ignore_user_abort(true);

        $generation = AiLessonGeneration::find($this->generationId);
        if (!$generation || $generation->status !== 'pending') {
            return;
        }

        // Задания и файлы создаются от имени методиста
        auth()->setUser(User::findOrFail($generation->user_id));
        app()->setLocale($generation->brief['locale'] ?? 'ru');

        $generation->status = 'running';
        $generation->total = $service->stepsTotal($generation->plan, $generation->brief);
        $generation->save();

        try {
            [, $skipped] = $service->generate($generation, function (int $step, string $label) use ($generation) {
                $generation->progress = $step;
                $generation->step = $label;
                $generation->save();
            });

            $generation->status = 'done';
            $generation->progress = $generation->total;
            // Задания, которые не прошли проверку обработчика, — показать методисту
            $generation->error = $skipped ? json_encode($skipped) : null;
            $generation->save();
        } catch (\Throwable $e) {
            \Log::error('AI lesson generation failed', ['id' => $generation->generation_id, 'error' => $e->getMessage()]);
            $generation->status = 'failed';
            $generation->error = mb_substr($e->getMessage(), 0, 1000);
            $generation->save();
        }

        $this->notify($generation);
    }

    /**
     * Методист закрыл окно, не дождавшись, — сообщаем в колокольчик:
     * урок готов (ссылка на черновик) или создать не получилось
     */
    protected function notify(AiLessonGeneration $generation): void
    {
        if (Cache::has(self::watchKey($generation->uuid))) {
            return;
        }

        $notifications = app(NotificationService::class);
        $lesson = $generation->lesson_id ? $notifications->lessonInfo($generation->lesson_id) : ['name' => null, 'link' => null];
        $notifications->send(
            [$generation->user_id],
            $generation->status === 'done' ? 'ai_lesson_ready' : 'ai_lesson_failed',
            ['lesson' => $lesson['name'] ?: ($generation->plan['lesson_name'] ?? '')],
            $lesson['link']
        );
    }
}
