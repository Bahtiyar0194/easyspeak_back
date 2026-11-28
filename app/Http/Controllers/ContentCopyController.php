<?php

namespace App\Http\Controllers;

use App\Models\Language;
use App\Services\ContentCopyService;
use App\Services\CourseAccess;
use DB;
use Validator;
use Illuminate\Http\Request;

/**
 * Скопировать понравившийся урок или задание в свой курс.
 *
 * Источник — любой курс, который пользователь видит (маршрут под
 * course_access:view). Куда — только курс, который он может править.
 * Ресурсы источника должны подходить курсу назначения: в курс школы — из курса
 * EasySpeak или своей школы, в курс EasySpeak — только из курса EasySpeak
 */
class ContentCopyController extends Controller
{
    protected $access;
    protected $copier;

    public function __construct(Request $request, CourseAccess $access, ContentCopyService $copier)
    {
        $this->access = $access;
        $this->copier = $copier;
        app()->setLocale($request->header('Accept-Language'));
    }

    /**
     * Куда можно копировать: курсы, которые пользователь правит, с уровнями и
     * разделами (для задания — ещё и уроками)
     */
    public function get_targets(Request $request)
    {
        $user = auth()->user();
        $withLessons = $request->input('for') === 'task';
        $language = Language::where('lang_tag', $request->header('Accept-Language'))->first() ?? Language::first();

        $courses = DB::table('courses')
            ->leftJoin('courses_lang', function ($join) use ($language) {
                $join->on('courses_lang.course_id', '=', 'courses.course_id')
                    ->where('courses_lang.lang_id', $language->lang_id);
            })
            ->where(fn ($q) => $this->access->scopeVisible($q, $user))
            ->orderBy('courses.course_id')
            ->get(['courses.course_id', 'courses.school_id', 'courses.course_name_slug', 'courses_lang.course_name'])
            ->filter(fn ($course) => $this->access->canEdit($user, $course))
            ->values();

        $courseIds = $courses->pluck('course_id')->all();

        $levels = DB::table('course_levels')
            ->leftJoin('course_levels_lang', function ($join) use ($language) {
                $join->on('course_levels_lang.level_id', '=', 'course_levels.level_id')
                    ->where('course_levels_lang.lang_id', $language->lang_id);
            })
            ->whereIn('course_levels.course_id', $courseIds ?: [0])
            ->orderBy('course_levels.level_id')
            ->get(['course_levels.level_id', 'course_levels.course_id', 'course_levels.level_slug', 'course_levels_lang.level_name'])
            ->groupBy('course_id');

        $levelIds = $levels->flatten()->pluck('level_id')->all();

        $sections = DB::table('course_sections')
            ->whereIn('level_id', $levelIds ?: [0])
            ->orderBy('sort_num')
            ->get(['section_id', 'level_id', 'section_name'])
            ->groupBy('level_id');

        $lessons = collect();
        if ($withLessons) {
            $sectionIds = $sections->flatten()->pluck('section_id')->all();
            $lessons = DB::table('lessons')
                ->whereIn('section_id', $sectionIds ?: [0])
                ->orderBy('sort_num')
                ->get(['lesson_id', 'section_id', 'lesson_name'])
                ->groupBy('section_id');
        }

        $tree = $courses->map(function ($course) use ($levels, $sections, $lessons, $withLessons) {
            return [
                'course_id' => $course->course_id,
                'course_name' => $course->course_name,
                'levels' => collect($levels->get($course->course_id, []))->map(function ($level) use ($sections, $lessons, $withLessons) {
                    return [
                        'level_id' => $level->level_id,
                        'level_name' => $level->level_name,
                        'sections' => collect($sections->get($level->level_id, []))->map(function ($section) use ($lessons, $withLessons) {
                            $item = ['section_id' => $section->section_id, 'section_name' => $section->section_name];
                            if ($withLessons) {
                                $item['lessons'] = collect($lessons->get($section->section_id, []))
                                    ->map(fn ($l) => ['lesson_id' => $l->lesson_id, 'lesson_name' => $l->lesson_name])
                                    ->values();
                            }
                            return $item;
                        })->values(),
                    ];
                })->values(),
            ];
        });

        return response()->json(['courses' => $tree], 200);
    }

    public function copy_lesson(Request $request)
    {
        $validator = Validator::make($request->all(), ['target_section_id' => 'required|numeric']);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $target = $this->access->findCourse($this->access->courseIdBySection($request->target_section_id));
        $source = $this->access->findCourse($this->access->courseIdByLesson($request->lesson_id));
        if ($error = $this->targetError($target, $source)) {
            return $error;
        }

        $user = auth()->user();
        $newLessonId = DB::transaction(fn () => $this->copier->copyLesson($request->lesson_id, $request->target_section_id, $user->user_id));

        return response()->json($this->lessonLink($newLessonId), 200);
    }

    public function copy_task(Request $request)
    {
        $validator = Validator::make($request->all(), ['target_lesson_id' => 'required|numeric']);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $target = $this->access->findCourse($this->access->courseIdByLesson($request->target_lesson_id));
        $source = $this->access->findCourse($this->access->courseIdByTask($request->task_id));
        if ($error = $this->targetError($target, $source)) {
            return $error;
        }

        $user = auth()->user();
        $newTaskId = DB::transaction(fn () => $this->copier->copyTask($request->task_id, $request->target_lesson_id, $user->user_id));

        return response()->json(array_merge(['task_id' => $newTaskId], $this->lessonLink($request->target_lesson_id)), 200);
    }

    // ===== Вспомогательное =====

    /** Курс назначения свой, а ресурсы источника ему подходят */
    protected function targetError($target, $source)
    {
        if (!$target || !$source) {
            return response()->json(['message' => 'Not found'], 404);
        }
        if (!$this->access->canEdit(auth()->user(), $target)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        // Источник — EasySpeak или та же школа, что у курса назначения
        if ($source->school_id !== null && (int) $source->school_id !== (int) $target->school_id) {
            return response()->json(['message' => 'Forbidden resource'], 403);
        }
        return null;
    }

    /** Части адреса урока для перехода после копирования */
    protected function lessonLink($lessonId): array
    {
        $row = DB::table('lessons')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->join('courses', 'courses.course_id', '=', 'course_levels.course_id')
            ->where('lessons.lesson_id', $lessonId)
            ->first(['lessons.lesson_id', 'lessons.section_id', 'course_levels.level_slug', 'courses.course_name_slug']);

        return [
            'lesson_id' => $row->lesson_id,
            'section_id' => $row->section_id,
            'level_slug' => $row->level_slug,
            'course_slug' => $row->course_name_slug,
        ];
    }
}
