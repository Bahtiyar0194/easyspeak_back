<?php

namespace App\Jobs;

use App\Models\AiLessonGeneration;
use App\Models\User;
use App\Services\AiLessonService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Создание урока по утверждённому плану. Запускается после ответа браузеру
 * (dispatchAfterResponse) — не нужен постоянно работающий queue:work.
 * Ход пишется в ai_lesson_generations, фронт опрашивает статус
 */
class GenerateAiLessonJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 900;

    protected $generationId;

    public function __construct(int $generationId)
    {
        $this->generationId = $generationId;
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
    }
}
