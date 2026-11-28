<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseLevel;
use App\Models\Language;
use App\Services\CourseAccess;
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
        $lang = $request->header('Accept-Language') === 'kk' ? 'kk' : 'ru';
        $languages = collect(config('course_languages'))
            ->map(function ($names, $code) use ($lang) {
                return ['code' => $code, 'name' => $names[$lang] ?? $code];
            })
            ->values();

        return response()->json([
            'languages' => $languages,
            'can_create' => $this->canCreate(auth()->user()),
        ], 200);
    }

    public function create_course(Request $request)
    {
        $user = auth()->user();
        if (!$this->canCreate($user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validator = Validator::make($request->all(), $this->courseRules());
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $course = DB::transaction(function () use ($request, $user) {
            $course = new Course();
            // Суперадмин создаёт курс платформы, остальные — курс своей школы
            $course->school_id = $user->hasRole('super_admin') ? null : $user->school_id;
            $course->course_name_slug = $this->uniqueCourseSlug($request->course_name_ru);
            $course->target_lang = $request->target_lang;
            $course->show_status_id = 1;
            // Новый курс — черновик: ученики увидят его после публикации
            $course->is_published = 0;
            $course->save();

            $this->saveCourseLang($course->course_id, $request);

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

        $validator = Validator::make($request->all(), $this->courseRules());
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        DB::transaction(function () use ($request, $course) {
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
            $this->saveCourseLang($course->course_id, $request);
        });

        return response()->json(['course_name_slug' => $course->course_name_slug], 200);
    }

    /** Данные курса для формы правки: названия и описания на всех языках */
    public function get_course_for_edit(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();

        $langs = DB::table('courses_lang')
            ->join('languages', 'languages.lang_id', '=', 'courses_lang.lang_id')
            ->where('courses_lang.course_id', $course->course_id)
            ->get(['languages.lang_tag', 'courses_lang.course_name', 'courses_lang.course_description']);

        $byLang = $langs->keyBy('lang_tag');

        return response()->json([
            'course_name_slug' => $course->course_name_slug,
            'target_lang' => $course->target_lang,
            'is_published' => (bool) $course->is_published,
            'course_poster_file' => $course->course_poster_file,
            'course_name_ru' => optional($byLang->get('ru'))->course_name,
            'course_name_kk' => optional($byLang->get('kk'))->course_name,
            'course_description_ru' => optional($byLang->get('ru'))->course_description,
            'course_description_kk' => optional($byLang->get('kk'))->course_description,
        ], 200);
    }

    public function add_level(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();

        $validator = Validator::make($request->all(), $this->levelRules());
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $level = DB::transaction(function () use ($request, $course) {
            $level = new CourseLevel();
            $level->course_id = $course->course_id;
            $level->level_slug = $this->uniqueLevelSlug($course->course_id, $request->level_name_ru);
            // Ученики школы получают уровень через группу; без группы — закрыт
            $level->is_available_always = 0;
            $level->save();

            $this->saveLevelLang($level->level_id, $request);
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

        $validator = Validator::make($request->all(), $this->levelRules());
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $this->saveLevelLang($level->level_id, $request);

        return response()->json(['level_slug' => $level->level_slug], 200);
    }

    /** Данные уровня для формы правки */
    public function get_level_for_edit(Request $request)
    {
        $course = Course::where('course_name_slug', $request->course_slug)->firstOrFail();
        $level = CourseLevel::where('course_id', $course->course_id)
            ->where('level_slug', $request->level_slug)
            ->firstOrFail();

        $byLang = DB::table('course_levels_lang')
            ->join('languages', 'languages.lang_id', '=', 'course_levels_lang.lang_id')
            ->where('course_levels_lang.level_id', $level->level_id)
            ->get(['languages.lang_tag', 'course_levels_lang.level_name', 'course_levels_lang.level_description'])
            ->keyBy('lang_tag');

        return response()->json([
            'level_slug' => $level->level_slug,
            'level_name_ru' => optional($byLang->get('ru'))->level_name,
            'level_name_kk' => optional($byLang->get('kk'))->level_name,
            'level_description_ru' => optional($byLang->get('ru'))->level_description,
            'level_description_kk' => optional($byLang->get('kk'))->level_description,
        ], 200);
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

    protected function courseRules(): array
    {
        return [
            'course_name_ru' => 'required|string|between:2,100',
            'course_name_kk' => 'required|string|between:2,100',
            'course_description_ru' => 'nullable|string|max:1000',
            'course_description_kk' => 'nullable|string|max:1000',
            'target_lang' => ['required', Rule::in(array_keys(config('course_languages')))],
            'poster' => 'nullable|file|mimes:jpeg,jpg,png,webp|max:5120',
            'is_published' => 'nullable|boolean',
        ];
    }

    protected function levelRules(): array
    {
        return [
            'level_name_ru' => 'required|string|between:1,100',
            'level_name_kk' => 'required|string|between:1,100',
            'level_description_ru' => 'nullable|string|max:1000',
            'level_description_kk' => 'nullable|string|max:1000',
        ];
    }

    /** Названия и описания курса на каждом языке интерфейса (kk, ru) */
    protected function saveCourseLang($courseId, Request $request): void
    {
        foreach (Language::all() as $language) {
            $tag = $language->lang_tag === 'kk' ? 'kk' : 'ru';
            DB::table('courses_lang')->updateOrInsert(
                ['course_id' => $courseId, 'lang_id' => $language->lang_id],
                [
                    'course_name' => trim($request->input('course_name_' . $tag)),
                    'course_description' => (string) $request->input('course_description_' . $tag, ''),
                    'course_content' => '',
                    'updated_at' => now(),
                ]
            );
        }
    }

    protected function saveLevelLang($levelId, Request $request): void
    {
        foreach (Language::all() as $language) {
            $tag = $language->lang_tag === 'kk' ? 'kk' : 'ru';
            DB::table('course_levels_lang')->updateOrInsert(
                ['level_id' => $levelId, 'lang_id' => $language->lang_id],
                [
                    'level_name' => trim($request->input('level_name_' . $tag)),
                    'level_description' => (string) $request->input('level_description_' . $tag, ''),
                    'updated_at' => now(),
                ]
            );
        }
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
