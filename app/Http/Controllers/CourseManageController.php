<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseLevel;
use App\Models\Language;
use App\Jobs\TranslateCourseContentJob;
use App\Services\ContentLanguages;
use App\Services\CourseAccess;
use App\Services\CourseTranslationService;
use DB;
use Image;
use Str;
use Validator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Создание и правка курсов и уровней.
 *
 * Курс платформы (school_id = NULL) создаёт суперадминистратор, курс школы —
 * её владелец или методист. Менять курс и его уровни можно по правилу
 * CourseAccess::canEdit (маршруты под course_access:edit)
 */
class CourseManageController extends Controller
{
    protected $access;

    public function __construct(Request $request, CourseAccess $access)
    {
        $this->access = $access;
        app()->setLocale($request->header('Accept-Language'));
    }

    /** Для формы курса: изучаемые языки и можно ли создавать курсы */
    public function get_form_attributes(Request $request)
    {
        $lang = app()->getLocale();
        $languages = collect(config('course_languages'))
            ->map(function ($names, $code) use ($lang) {
                return ['code' => $code, 'name' => $names[$lang] ?? $names['ru'] ?? $code];
            })
            ->values();

        return response()->json([
            'languages' => $languages,
            // Языки, на которые можно переводить слова, фразы и названия курса
            'translation_languages' => $this->translationLanguages(),
            'default_translation_languages' => ContentLanguages::defaultTags(),
            'can_create' => $this->canCreate(auth()->user()),
        ], 200);
    }

    public function create_course(Request $request)
    {
        $user = auth()->user();
        if (!$this->canCreate($user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $tags = $this->requestTags($request);
        $validator = Validator::make($request->all(), $this->courseRules($tags));
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $course = DB::transaction(function () use ($request, $user, $tags) {
            $course = new Course();
            // Суперадмин создаёт курс платформы, остальные — курс своей школы
            $course->school_id = $user->hasRole('super_admin') ? null : $user->school_id;
            $course->course_name_slug = $this->uniqueCourseSlug($request->input('course_name_' . $tags[0]));
            $course->target_lang = $request->target_lang;
            $course->show_status_id = 1;
            // Новый курс — черновик: ученики увидят его после публикации
            $course->is_published = 0;
            $course->save();

            ContentLanguages::setForCourse($course->course_id, $tags);
            $this->saveCourseLang($course->course_id, $request, $tags);

            if ($request->hasFile('poster')) {
                $course->course_poster_file = $this->savePoster($request->file('poster'));
                $course->save();
            }

            return $course;
        });

        return response()->json([
            'course_id' => $course->course_id,
            'course_name_slug' => $course->course_name_slug,
        ], 200);
    }

    public function update_course(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();

        $tags = $this->requestTags($request, $course->course_id);
        $validator = Validator::make($request->all(), $this->courseRules($tags));
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $before = ContentLanguages::tagsForCourse($course->course_id);
        DB::transaction(function () use ($request, $course, $tags, $before) {
            $course->target_lang = $request->target_lang;
            if ($request->has('is_published')) {
                $course->is_published = $request->boolean('is_published') ? 1 : 0;
            }

            if ($request->hasFile('poster')) {
                $old = $course->course_poster_file;
                $course->course_poster_file = $this->savePoster($request->file('poster'));
                $this->deletePoster($old);
            } elseif ($request->boolean('remove_poster')) {
                $this->deletePoster($course->course_poster_file);
                $course->course_poster_file = null;
            }

            $course->save();
            if ($tags !== $before) {
                ContentLanguages::setForCourse($course->course_id, $tags);
            }
            $this->saveCourseLang($course->course_id, $request, $tags);
        });

        // Языки курса изменились — пересобрать запасные переводы всего содержимого
        if ($tags !== $before) {
            ContentLanguages::syncCourse($course->course_id);
        }

        return response()->json([
            'course_name_slug' => $course->course_name_slug,
            // Новые языки, на которые ещё не переведены слова, фразы, задания
            'untranslated' => $this->untranslated($course->course_id, array_diff($tags, $before)),
        ], 200);
    }

    /** Данные курса для формы правки: названия и описания на всех языках */
    public function get_course_for_edit(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();

        $byLang = ContentLanguages::real('courses_lang', $course->course_id);
        $tags = ContentLanguages::tagsForCourse($course->course_id);

        $data = [
            'course_name_slug' => $course->course_name_slug,
            'target_lang' => $course->target_lang,
            'is_published' => (bool) $course->is_published,
            'course_poster_file' => $course->course_poster_file,
            'translation_langs' => $tags,
            // Языки курса, на которые часть содержимого ещё не переведена
            'untranslated' => $this->untranslated($course->course_id, $tags),
        ];
        // course_name_{tag} / course_description_{tag} на всех языках, где есть перевод
        foreach ($byLang as $tag => $row) {
            $data['course_name_' . $tag] = $row->course_name;
            $data['course_description_' . $tag] = $row->course_description;
        }

        return response()->json($data, 200);
    }

    public function add_level(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();

        $tags = ContentLanguages::tagsForCourse($course->course_id);
        $validator = Validator::make($request->all(), $this->levelRules($tags));
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $level = DB::transaction(function () use ($request, $course, $tags) {
            $level = new CourseLevel();
            $level->course_id = $course->course_id;
            $level->level_slug = $this->uniqueLevelSlug($course->course_id, $request->input('level_name_' . $tags[0]));
            // Ученики школы получают уровень через группу; без группы — закрыт
            $level->is_available_always = 0;
            $level->save();

            $this->saveLevelLang($level->level_id, $request, $tags, $course->course_id);
            return $level;
        });

        return response()->json(['level_slug' => $level->level_slug], 200);
    }

    public function update_level(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $level = CourseLevel::where('course_id', $course->course_id)
            ->where('level_slug', $request->level_slug)
            ->firstOrFail();

        $tags = ContentLanguages::tagsForCourse($course->course_id);
        $validator = Validator::make($request->all(), $this->levelRules($tags));
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $this->saveLevelLang($level->level_id, $request, $tags, $course->course_id);

        return response()->json(['level_slug' => $level->level_slug], 200);
    }

    /** Данные уровня для формы правки */
    public function get_level_for_edit(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $level = CourseLevel::where('course_id', $course->course_id)
            ->where('level_slug', $request->level_slug)
            ->firstOrFail();

        $data = [
            'level_slug' => $level->level_slug,
            'translation_langs' => ContentLanguages::tagsForCourse($course->course_id),
        ];
        foreach (ContentLanguages::real('course_levels_lang', $level->level_id) as $tag => $row) {
            $data['level_name_' . $tag] = $row->level_name;
            $data['level_description_' . $tag] = $row->level_description;
        }

        return response()->json($data, 200);
    }

    /**
     * Языки перевода курса — для полей перевода в формах (слово, фраза,
     * задание, категория словаря). Курс — по course_id, lesson_id или section_id
     */
    public function content_langs(Request $request)
    {
        $courseId = null;
        if ($request->filled('course_id')) {
            $courseId = (int) $request->course_id;
        } elseif ($request->filled('lesson_id')) {
            $courseId = ContentLanguages::courseIdForLesson($request->lesson_id);
        } elseif ($request->filled('section_id')) {
            $courseId = DB::table('course_sections')
                ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
                ->where('course_sections.section_id', $request->section_id)
                ->value('course_levels.course_id');
        }

        return response()->json(['langs' => ContentLanguages::tagsForCourse($courseId ? (int) $courseId : null)], 200);
    }

    /**
     * Перевести с ИИ содержимое курса на один из его языков (записи, у которых
     * перевода на этот язык ещё нет). Идёт в фоне — ход в translate_status
     */
    public function translate_content(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $tag = (string) $request->input('lang');

        if (!in_array($tag, ContentLanguages::tagsForCourse($course->course_id), true)) {
            return response()->json(['lang' => [trans('validation.in', ['attribute' => 'lang'])]], 422);
        }

        $current = CourseTranslationService::status($course->course_id, $tag);
        if (!$current || !in_array($current['status'] ?? '', ['pending', 'running'], true)) {
            TranslateCourseContentJob::start($course->course_id, $tag, auth()->id());
        }

        return response()->json(CourseTranslationService::status($course->course_id, $tag), 200);
    }

    public function translate_status(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $status = CourseTranslationService::status($course->course_id, (string) $request->input('lang'));

        return response()->json($status ?? ['status' => 'none'], 200);
    }

    /** Опубликовать курс или вернуть в черновики (is_published = 1 / 0) */
    public function publish_course(Request $request)
    {
        $validator = Validator::make($request->all(), ['is_published' => 'required|boolean']);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $course->is_published = $request->boolean('is_published') ? 1 : 0;
        $course->save();

        return response()->json(['is_published' => (bool) $course->is_published], 200);
    }

    /**
     * Удалить курс целиком (уровни, разделы, уроки, задания, слова и фразы курса).
     * Нельзя, если по курсу уже учатся (см. deleteBlocker)
     */
    public function delete_course(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $levelIds = CourseLevel::where('course_id', $course->course_id)->pluck('level_id')->all();

        $reason = $this->deleteBlocker($levelIds);
        if (!$reason && DB::table('quiz_levels')->where('course_id', $course->course_id)->exists()) {
            $reason = 'has_quiz';
        }
        $wordIds = DB::table('dictionary')->where('course_id', $course->course_id)->pluck('word_id')->all();
        $sentenceIds = DB::table('sentences')->where('course_id', $course->course_id)->pluck('sentence_id')->all();

        // Слова и фразы курса удаляются вместе с ним — и каскадом пропали бы
        // из заданий других курсов (слова платформы берут школы)
        if (!$reason && $this->usedInOtherCourses($course->course_id, $wordIds, $sentenceIds)) {
            $reason = 'resources_in_use';
        }
        if ($reason) {
            return response()->json(['reason' => $reason], 409);
        }

        $poster = $course->course_poster_file;
        DB::transaction(function () use ($course, $wordIds, $sentenceIds) {
            // У переводов внешний ключ без каскада
            if ($wordIds) {
                DB::table('dictionary_translate')->whereIn('word_id', $wordIds)->delete();
            }
            if ($sentenceIds) {
                DB::table('sentences_translate')->whereIn('sentence_id', $sentenceIds)->delete();
            }
            $course->delete();
        });
        $this->deletePoster($poster);

        return response()->json('success', 200);
    }

    public function delete_level(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $level = CourseLevel::where('course_id', $course->course_id)
            ->where('level_slug', $request->level_slug)
            ->firstOrFail();

        $reason = $this->deleteBlocker([$level->level_id]);
        if ($reason) {
            return response()->json(['reason' => $reason], 409);
        }

        DB::transaction(function () use ($level) {
            $level->delete();
        });

        return response()->json('success', 200);
    }

    // ===== Вспомогательное =====

    /**
     * Почему уровни нельзя удалить: удаление каскадом снесло бы группы,
     * конференции, оплаты и прогресс учеников. null — можно удалять
     */
    protected function deleteBlocker(array $levelIds): ?string
    {
        if (!$levelIds) {
            return null;
        }

        if (DB::table('groups')->whereIn('level_id', $levelIds)->exists()) {
            return 'has_groups';
        }

        $lessonIds = DB::table('lessons')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->whereIn('course_sections.level_id', $levelIds)
            ->pluck('lessons.lesson_id')
            ->all();

        $hasLearners = DB::table('learner_level_payments')->whereIn('level_id', $levelIds)->exists()
            || DB::table('b2c_conferences_levels')->whereIn('level_id', $levelIds)->exists()
            || ($lessonIds && (
                DB::table('lesson_progress')->whereIn('lesson_id', $lessonIds)->exists()
                || DB::table('bought_lessons')->whereIn('lesson_id', $lessonIds)->exists()
                || DB::table('conferences')->whereIn('lesson_id', $lessonIds)->exists()
                || DB::table('user_quiz_result')->whereIn('lesson_id', $lessonIds)->exists()
                || DB::table('completed_tasks')
                    ->join('tasks', 'tasks.task_id', '=', 'completed_tasks.task_id')
                    ->whereIn('tasks.lesson_id', $lessonIds)
                    ->exists()
            ));

        return $hasLearners ? 'has_learners' : null;
    }

    /** Слова / фразы курса используются в заданиях или словарях уроков других курсов */
    protected function usedInOtherCourses($courseId, array $wordIds, array $sentenceIds): bool
    {
        $lessonCourse = function ($query, string $lessonColumn) use ($courseId) {
            return $query
                ->join('lessons', 'lessons.lesson_id', '=', $lessonColumn)
                ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
                ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
                ->where('course_levels.course_id', '!=', $courseId)
                ->exists();
        };

        if ($wordIds) {
            if ($lessonCourse(
                DB::table('task_words')->join('tasks', 'tasks.task_id', '=', 'task_words.task_id')
                    ->whereIn('task_words.word_id', $wordIds),
                'tasks.lesson_id'
            )) {
                return true;
            }
            if ($lessonCourse(
                DB::table('lesson_dictionary')
                    ->join('lesson_dictionary_category', 'lesson_dictionary_category.category_id', '=', 'lesson_dictionary.category_id')
                    ->whereIn('lesson_dictionary.word_id', $wordIds),
                'lesson_dictionary_category.lesson_id'
            )) {
                return true;
            }
        }

        if ($sentenceIds && $lessonCourse(
            DB::table('task_sentences')->join('tasks', 'tasks.task_id', '=', 'task_sentences.task_id')
                ->whereIn('task_sentences.sentence_id', $sentenceIds),
            'tasks.lesson_id'
        )) {
            return true;
        }

        return false;
    }

    /** Создавать курсы: суперадмин (курс платформы), владелец и методист (курс школы) */
    protected function canCreate($user): bool
    {
        return $user !== null && $user->hasRole(['super_admin', 'school_owner', 'methodist']);
    }

    protected function courseRules(array $tags): array
    {
        $rules = [];
        foreach ($tags as $tag) {
            $rules['course_name_' . $tag] = 'required|string|between:2,100';
            $rules['course_description_' . $tag] = 'nullable|string|max:1000';
        }

        return $rules + [
            'translation_langs' => 'nullable|array|min:1',
            'translation_langs.*' => ['string', Rule::in(array_keys($this->translationLanguagesByTag()))],
            'target_lang' => ['required', Rule::in(array_keys(config('course_languages')))],
            'poster' => 'nullable|file|mimes:jpeg,jpg,png,webp|max:5120',
            'is_published' => 'nullable|boolean',
        ];
    }

    protected function levelRules(array $tags): array
    {
        $rules = [];
        foreach ($tags as $tag) {
            $rules['level_name_' . $tag] = 'required|string|between:1,100';
            $rules['level_description_' . $tag] = 'nullable|string|max:1000';
        }

        return $rules;
    }

    /** Языки перевода из формы курса; не прислали — текущие языки курса (или по умолчанию) */
    protected function requestTags(Request $request, ?int $courseId = null): array
    {
        $allowed = array_keys($this->translationLanguagesByTag());
        $tags = array_values(array_unique(array_filter(
            (array) $request->input('translation_langs', []),
            fn ($t) => in_array($t, $allowed, true)
        )));

        return $tags ?: ($courseId ? ContentLanguages::tagsForCourse($courseId) : ContentLanguages::defaultTags());
    }

    /** Все языки перевода: [{code, name}] — название на самом языке */
    protected function translationLanguages(): array
    {
        return array_values(array_map(
            fn ($l) => ['code' => $l->lang_tag, 'name' => $l->lang_name],
            ContentLanguages::all()
        ));
    }

    protected function translationLanguagesByTag(): array
    {
        return collect(ContentLanguages::all())->keyBy('lang_tag')->all();
    }

    /** Сколько записей курса без перевода на каждый из языков: [{code, count}] */
    protected function untranslated(int $courseId, array $tags): array
    {
        $out = [];
        foreach ($tags as $tag) {
            $count = ContentLanguages::missingCount($courseId, ContentLanguages::idByTag($tag));
            if ($count > 0) {
                $out[] = ['code' => $tag, 'count' => $count];
            }
        }

        return $out;
    }

    /** Названия и описания курса на языках курса; остальные языки — запасные копии */
    protected function saveCourseLang($courseId, Request $request, array $tags): void
    {
        foreach ($tags as $tag) {
            ContentLanguages::put('courses_lang', $courseId, ContentLanguages::idByTag($tag), [
                'course_name' => trim($request->input('course_name_' . $tag)),
                'course_description' => (string) $request->input('course_description_' . $tag, ''),
                'course_content' => '',
            ]);
        }
        ContentLanguages::sync('courses_lang', $courseId, $courseId);
    }

    protected function saveLevelLang($levelId, Request $request, array $tags, int $courseId): void
    {
        foreach ($tags as $tag) {
            ContentLanguages::put('course_levels_lang', $levelId, ContentLanguages::idByTag($tag), [
                'level_name' => trim($request->input('level_name_' . $tag)),
                'level_description' => (string) $request->input('level_description_' . $tag, ''),
            ]);
        }
        ContentLanguages::sync('course_levels_lang', $levelId, $courseId);
    }

    /**
     * Slug курса уникален на всю платформу (адреса /dashboard/courses/{slug}).
     * Из названия (транслитерация); занят — добавляем -2, -3…
     */
    protected function uniqueCourseSlug(string $name): string
    {
        $base = Str::slug(Str::ascii($name)) ?: 'course';
        $base = substr($base, 0, 60);
        $slug = $base;
        $i = 2;
        while (DB::table('courses')->where('course_name_slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }

    /** Slug уровня уникален внутри курса */
    protected function uniqueLevelSlug($courseId, string $name): string
    {
        $base = Str::slug(Str::ascii($name)) ?: 'level';
        $base = substr($base, 0, 60);
        $slug = $base;
        $i = 2;
        while (DB::table('course_levels')->where('course_id', $courseId)->where('level_slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }

    /** Обложка 3:2 (1200×800 JPEG), отдаётся через media/get/{file} */
    protected function savePoster($file): string
    {
        $name = 'course_' . Str::random(32) . '.jpg';
        Image::make($file->getRealPath())
            ->orientate()
            ->fit(1200, 800)
            ->encode('jpg', 85)
            ->save(storage_path('app/public/' . $name));
        return $name;
    }

    protected function deletePoster($name): void
    {
        if ($name && preg_match('/^course_[A-Za-z0-9]{32}\.jpg$/', $name)) {
            $path = storage_path('app/public/' . $name);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
