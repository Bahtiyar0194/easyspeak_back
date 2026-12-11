<?php

namespace App\Jobs;

use App\Services\CourseTranslationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Перевести содержимое курса на новый язык курса (кнопка «Перевести с ИИ»
 * в настройках курса). Очередь «ai», как у уроков ИИ; без очереди — после
 * ответа браузеру. Ход — CourseTranslationService::status()
 */
class TranslateCourseContentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 900;
    public $tries = 1;

    protected $courseId;
    protected $tag;
    /** Кто запустил перевод — расход ИИ записывается на его школу */
    protected $userId;

    public function __construct(int $courseId, string $tag, ?int $userId = null)
    {
        $this->courseId = $courseId;
        $this->tag = $tag;
        $this->userId = $userId;
        $this->onQueue(GenerateAiLessonJob::QUEUE);
    }

    public static function start(int $courseId, string $tag, ?int $userId = null): void
    {
        CourseTranslationService::setStatus($courseId, $tag, ['status' => 'pending', 'done' => 0, 'total' => 0]);

        if (config('queue.default') === 'sync') {
            self::dispatchAfterResponse($courseId, $tag, $userId);
        } else {
            self::dispatch($courseId, $tag, $userId);
        }
    }

    public function handle(CourseTranslationService $service)
    {
        @set_time_limit(0);
        ignore_user_abort(true);

        \App\Services\AiUsage::actingAs($this->userId);

        try {
            $service->translate($this->courseId, $this->tag);
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    public function failed(\Throwable $e): void
    {
        \Log::error('Course translation failed', ['course' => $this->courseId, 'lang' => $this->tag, 'error' => $e->getMessage()]);
        $status = CourseTranslationService::status($this->courseId, $this->tag) ?? [];
        CourseTranslationService::setStatus($this->courseId, $this->tag, ['status' => 'failed'] + $status);
    }
}
