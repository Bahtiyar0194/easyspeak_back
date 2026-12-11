<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateAiLessonJob;
use App\Models\AiLessonGeneration;
use App\Models\Language;
use App\Services\AiLessonService;
use App\Services\AiLimits;
use App\Services\AiUsage;
use App\Services\CourseLanguage;
use App\Services\CourseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Урок с ИИ: бриф → план (методист правит) → создание черновика в фоне.
 * Доступно владельцу школы и методисту (и суперадмину — для курсов
 * платформы), только для курсов, которые пользователь может редактировать
 */
class AiLessonController extends Controller
{
    protected $service;

    public function __construct(AiLessonService $service)
    {
        $this->service = $service;
    }

    /** Язык интерфейса (уже приведён SetLocale к kk / ru / en / uz / ky) */
    protected function locale(Request $request): string
    {
        return app()->getLocale();
    }

    /** Может ли пользователь создавать уроки с ИИ в этом разделе */
    protected function allowed($sectionId): bool
    {
        $user = auth()->user();

        return $user->hasRole(['school_owner', 'methodist', 'super_admin'])
            && app(CourseService::class)->canEditSection($sectionId);
    }

    protected function sectionLanguage($sectionId): array
    {
        $courseId = DB::table('course_sections')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->where('course_sections.section_id', $sectionId)
            ->value('course_levels.course_id');

        // Переводы в плане — на языки перевода этого курса
        $this->service->useCourse($courseId ? (int) $courseId : null);

        return app(CourseLanguage::class)->forCourse($courseId);
    }

    /** Варианты для брифа: язык курса, типы уроков и заданий */
    public function options(Request $request)
    {
        if (!$this->allowed($request->section_id)) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        $locale = $this->locale($request);
        $langId = Language::forLocale($locale)->lang_id;
        $language = $this->sectionLanguage($request->section_id);
        $available = $this->service->availableTaskTypes($language);

        $taskNames = DB::table('types_of_tasks')
            ->join('types_of_tasks_lang', 'types_of_tasks_lang.task_type_id', '=', 'types_of_tasks.task_type_id')
            ->where('types_of_tasks_lang.lang_id', $langId)
            ->pluck('types_of_tasks_lang.task_type_name', 'types_of_tasks.task_type_slug');

        $lessonTypes = DB::table('types_of_lessons')
            ->join('types_of_lessons_lang', 'types_of_lessons_lang.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
            ->where('types_of_lessons_lang.lang_id', $langId)
            ->orderBy('types_of_lessons.lesson_type_id')
            ->get(['types_of_lessons.lesson_type_id', 'types_of_lessons.lesson_type_slug', 'types_of_lessons_lang.lesson_type_name']);

        return response()->json([
            'language' => ['code' => $language['code'], 'name' => $language[$locale] ?? $language['ru'] ?? $language['code']],
            // Языки перевода курса — поля перевода в плане
            'translation_langs' => $this->service->langs(),
            'task_types' => collect(array_keys(AiLessonService::TASK_TYPES))->map(fn ($slug) => [
                'slug' => $slug,
                'name' => $taskNames[$slug] ?? $slug,
                'available' => in_array($slug, $available, true),
            ])->values(),
            'lesson_types' => $lessonTypes,
            'cefr' => AiLessonService::CEFR,
            'ages' => AiLessonService::AGES,
            'minutes' => AiLessonService::MINUTES,
            // Бриф по умолчанию: как в прошлый раз у этого методиста в курсе
            'defaults' => $this->service->briefDefaults($request->section_id, auth()->user()->user_id),
            // Лимит уроков с ИИ школы курса (курсы платформы — без лимита)
            'limit' => app(AiLimits::class)->forSection($request->section_id),
        ], 200);
    }

    /** Подсказки тем следующего урока раздела (ИИ). Ничего не сохраняется */
    public function topics(Request $request)
    {
        if (!$this->allowed($request->section_id)) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Суточный потолок запросов исчерпан — подсказки просто не показываются
        if (app(AiLimits::class)->dailyRequestsExceeded($request->section_id)) {
            return response()->json(['topics' => []], 200);
        }

        $cefr = in_array($request->cefr, AiLessonService::CEFR, true) ? $request->cefr : 'A2';
        try {
            $topics = AiUsage::during('ai_lesson_topics', fn () => $this->service->suggestTopics(
                $request->section_id,
                $this->sectionLanguage($request->section_id),
                $cefr,
                $this->locale($request)
            ));
        } catch (\Throwable $e) {
            \Log::warning('AI lesson topics failed: ' . $e->getMessage());
            $topics = [];
        }

        return response()->json(['topics' => $topics], 200);
    }

    protected function validateBrief(Request $request, bool $needVoice)
    {
        $language = $this->sectionLanguage($request->section_id);
        $available = $this->service->availableTaskTypes($language);

        $rules = [
            'topic' => 'required|string|between:3,150',
            'goal' => 'nullable|string|max:300',
            'cefr' => 'required|in:' . implode(',', AiLessonService::CEFR),
            'age' => 'required|in:' . implode(',', AiLessonService::AGES),
            'minutes' => 'required|in:' . implode(',', AiLessonService::MINUTES),
            'lesson_type_id' => 'required|exists:types_of_lessons,lesson_type_id',
            'task_types' => 'required|array|min:1',
            'task_types.*' => 'in:' . implode(',', $available),
        ];
        if ($needVoice) {
            $rules['voice_id'] = 'required|string|max:64';
        }

        $validator = Validator::make($request->input('brief', []), $rules);

        return [$validator, $language];
    }

    protected function briefData(Request $request, bool $withVoice): array
    {
        $b = $request->input('brief', []);
        $brief = [
            'topic' => trim($b['topic']),
            'goal' => isset($b['goal']) ? trim($b['goal']) : null,
            'cefr' => $b['cefr'],
            'age' => $b['age'],
            'minutes' => (int) $b['minutes'],
            'lesson_type_id' => (int) $b['lesson_type_id'],
            // Порядок заданий — как в списке типов
            'task_types' => array_values(array_diff(
                array_intersect(array_keys(AiLessonService::TASK_TYPES), $b['task_types']),
                // Задания по картинкам — только если картинки к словам включены
                !empty($b['images']) ? [] : AiLessonService::IMAGE_TASKS
            )),
            'locale' => $this->locale($request),
            'images' => filter_var($b['images'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
        if ($withVoice) {
            $brief['voice_id'] = $b['voice_id'];
        }

        return $brief;
    }

    /** План урока от ИИ. Ничего не сохраняется */
    public function plan(Request $request)
    {
        if (!$this->allowed($request->section_id)) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        if ($limited = $this->dailyLimitResponse($request->section_id)) {
            return $limited;
        }

        [$validator, $language] = $this->validateBrief($request, false);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        @set_time_limit(180);

        try {
            $plan = AiUsage::during('ai_lesson_plan', fn () => $this->service->plan($this->briefData($request, false), $language, $this->service->knownWords($request->section_id)));
        } catch (\Throwable $e) {
            \Log::warning('AI lesson plan failed: ' . $e->getMessage());
            return response()->json(['message' => trans('auth.ai_lesson_plan_failed')], 502);
        }

        return response()->json(['plan' => $plan], 200);
    }

    /** «Другой вариант» одного блока плана; остальной план не меняется */
    public function regenerate(Request $request)
    {
        if (!$this->allowed($request->section_id)) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        if ($limited = $this->dailyLimitResponse($request->section_id)) {
            return $limited;
        }

        [$validator, $language] = $this->validateBrief($request, false);
        $blockValidator = Validator::make($request->all(), [
            'block' => 'required|in:material,words,phrases,task',
            'task_index' => 'required_if:block,task|nullable|integer|min:0',
            'wish' => 'nullable|string|max:300',
            'plan' => 'required|array',
        ]);
        if ($validator->fails() || $blockValidator->fails()) {
            return response()->json($validator->errors()->merge($blockValidator->errors()), 422);
        }

        @set_time_limit(180);

        $brief = $this->briefData($request, false);
        try {
            [$plan, $taskErrors] = AiUsage::during('ai_lesson_regenerate', fn () => $this->service->regenerate(
                $brief,
                $language,
                (array) $request->input('plan'),
                $request->block,
                $request->block === 'task' ? (int) $request->task_index : null,
                $request->wish ? trim($request->wish) : null,
                $this->service->knownWords($request->section_id)
            ));
        } catch (\Throwable $e) {
            \Log::warning('AI lesson regenerate failed: ' . $e->getMessage());
            return response()->json(['message' => trans('auth.ai_lesson_plan_failed')], 502);
        }

        return response()->json(['plan' => $plan, 'task_errors' => $taskErrors], 200);
    }

    /** Создать урок по утверждённому (поправленному) плану — в фоне */
    public function generate(Request $request)
    {
        if (!$this->allowed($request->section_id)) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Лимит уроков с ИИ в месяц по тарифу школы
        $limit = app(AiLimits::class)->forSection($request->section_id);
        if (!$limit['unlimited'] && $limit['left'] <= 0) {
            return response()->json([
                'message' => trans('auth.ai_lesson_limit_reached', [
                    'used' => $limit['used'],
                    'total' => $limit['total'],
                    'date' => \Carbon\Carbon::parse($limit['resets_at'])->translatedFormat('j F'),
                ]),
                'limit' => $limit,
            ], 429);
        }

        [$validator, $language] = $this->validateBrief($request, true);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $brief = $this->briefData($request, true);
        [$plan, $taskErrors] = $this->service->normalize((array) $request->input('plan', []), $brief['task_types']);
        // Методист добавил слово / фразу без перевода или стёр название — дописывает ИИ
        $plan = AiUsage::during('ai_lesson_create', fn () => $this->service->fillMissingTitles($plan, $language));
        $missing = $this->service->missingRequired($plan);

        if ($missing) {
            return response()->json(['missing' => $missing, 'task_errors' => $taskErrors], 422);
        }

        $generation = new AiLessonGeneration();
        $generation->uuid = (string) Str::uuid();
        $generation->section_id = $request->section_id;
        $generation->user_id = auth()->user()->user_id;
        $generation->brief = $brief;
        $generation->plan = $plan;
        $generation->total = $this->service->stepsTotal($plan, $brief);
        $generation->save();

        GenerateAiLessonJob::start($generation->generation_id);

        return response()->json(['uuid' => $generation->uuid, 'total' => $generation->total], 200);
    }

    /** Суточный потолок запросов мастера исчерпан — ответ 429, иначе null */
    protected function dailyLimitResponse($sectionId)
    {
        if (!app(AiLimits::class)->dailyRequestsExceeded($sectionId)) {
            return null;
        }

        return response()->json(['message' => trans('auth.ai_daily_limit')], 429);
    }

    /** Ход создания — фронт опрашивает, пока не done / failed */
    public function status(Request $request)
    {
        $generation = AiLessonGeneration::where('uuid', $request->uuid)
            ->where('user_id', auth()->user()->user_id)
            ->first();

        if (!$generation) {
            return response()->json(['message' => 'Not found'], 404);
        }

        // Методист следит за созданием в окне — уведомление в колокольчик не нужно
        Cache::put(GenerateAiLessonJob::watchKey($generation->uuid), true, 20);

        return response()->json([
            'status' => $generation->status,
            'progress' => $generation->progress,
            'total' => $generation->total,
            'step' => $generation->step,
            // Worker ещё не взял задание (занят другим уроком) — фронт пишет «в очереди»
            'queued' => $generation->status === 'pending' && $generation->created_at->lt(now()->subSeconds(15)),
            'lesson_id' => $generation->lesson_id,
            'stages' => $this->service->stages($generation->plan, $generation->brief, (int) $generation->progress),
            'error' => $generation->status === 'failed' ? trans('auth.ai_lesson_failed') : null,
            // Урок создан, но эти задания пропущены
            'skipped' => $generation->status === 'done' ? (json_decode($generation->error ?? '[]', true) ?: []) : [],
        ], 200);
    }
}
