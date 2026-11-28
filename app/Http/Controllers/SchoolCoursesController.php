<?php

namespace App\Http\Controllers;

use App\Models\Language;
use DB;
use Validator;
use Illuminate\Http\Request;

/**
 * Скрыть курсы EasySpeak для школы (настройка владельца).
 *
 * Скрытые курсы не видят ни сотрудники, ни ученики школы; слова, фразы и файлы
 * EasySpeak школа по-прежнему может брать в свои задания. Скрыть нельзя, пока
 * на курсах EasySpeak у школы есть активные группы
 */
class SchoolCoursesController extends Controller
{
    public function __construct(Request $request)
    {
        app()->setLocale($request->header('Accept-Language'));
    }

    public function get_platform_courses(Request $request)
    {
        $user = auth()->user();
        if (!$user->school_id) {
            return response()->json(['message' => 'School not found'], 404);
        }

        return response()->json([
            'hidden' => (bool) DB::table('schools')->where('school_id', $user->school_id)->value('hide_platform_courses'),
            'can_change' => $this->canChange($user),
            'active_groups' => $this->activePlatformGroups($user->school_id, $request),
        ], 200);
    }

    public function set_platform_courses(Request $request)
    {
        $user = auth()->user();
        if (!$this->canChange($user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validator = Validator::make($request->all(), ['hidden' => 'required|boolean']);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $hide = $request->boolean('hidden');

        if ($hide) {
            $groups = $this->activePlatformGroups($user->school_id, $request);
            if (count($groups) > 0) {
                return response()->json([
                    'reason' => 'has_active_groups',
                    'active_groups' => $groups,
                ], 409);
            }
        }

        DB::table('schools')->where('school_id', $user->school_id)->update([
            'hide_platform_courses' => $hide ? 1 : 0,
            'updated_at' => now(),
        ]);

        return response()->json(['hidden' => $hide], 200);
    }

    /** Переключать может владелец школы */
    protected function canChange($user): bool
    {
        return $user !== null && $user->school_id && $user->hasRole('school_owner');
    }

    /** Активные группы школы на уровнях курсов EasySpeak */
    protected function activePlatformGroups($schoolId, Request $request): array
    {
        $language = Language::where('lang_tag', $request->header('Accept-Language'))->first()
            ?? Language::first();

        return DB::table('groups')
            ->join('users as mentor', 'mentor.user_id', '=', 'groups.mentor_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'groups.level_id')
            ->join('courses', 'courses.course_id', '=', 'course_levels.course_id')
            ->leftJoin('courses_lang', function ($join) use ($language) {
                $join->on('courses_lang.course_id', '=', 'courses.course_id')
                    ->where('courses_lang.lang_id', $language->lang_id);
            })
            ->leftJoin('course_levels_lang', function ($join) use ($language) {
                $join->on('course_levels_lang.level_id', '=', 'course_levels.level_id')
                    ->where('course_levels_lang.lang_id', $language->lang_id);
            })
            ->where('mentor.school_id', $schoolId)
            ->where('groups.status_type_id', 1)
            ->whereNull('courses.school_id')
            ->orderBy('groups.group_name')
            ->get([
                'groups.group_id',
                'groups.group_name',
                'courses_lang.course_name',
                'course_levels_lang.level_name',
            ])
            ->all();
    }
}
