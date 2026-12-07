<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GroupInvite;
use App\Services\GroupStatus;
use DB;
use Illuminate\Http\Request;

/**
 * Ссылка-приглашение в группу (см. App\Services\GroupInvite).
 *
 *  - refresh / disable — персонал: создать или обновить ссылку, выключить;
 *  - info — без входа: что за группа (для страницы приглашения и регистрации);
 *  - join — вошедший ученик этой школы присоединяется к группе.
 *
 * Регистрация по ссылке — в AuthController::register (поле invite_token)
 */
class GroupInviteController extends Controller
{
    protected $invites;

    public function __construct(Request $request, GroupInvite $invites)
    {
        $this->invites = $invites;
        app()->setLocale($request->header('Accept-Language') ?: 'ru');
    }

    public function refresh(Request $request)
    {
        $group = $this->manageableGroup($request->group_id);
        if ($group instanceof \Illuminate\Http\JsonResponse) {
            return $group;
        }

        return response()->json(['invite_token' => $this->invites->refresh($group->group_id)], 200);
    }

    public function disable(Request $request)
    {
        $group = $this->manageableGroup($request->group_id);
        if ($group instanceof \Illuminate\Http\JsonResponse) {
            return $group;
        }

        $this->invites->disable($group->group_id);

        return response()->json(['invite_token' => null], 200);
    }

    /** Без входа: название группы, уровень, учитель и школа — ничего лишнего */
    public function info(Request $request)
    {
        $group = $this->invites->findByToken($request->token);
        if (!$group) {
            return response()->json(['reason' => 'invalid'], 404);
        }

        $language = DB::table('languages')->where('lang_tag', app()->getLocale())->value('lang_id');

        $level = DB::table('course_levels')
            ->leftJoin('course_levels_lang', function ($join) use ($language) {
                $join->on('course_levels.level_id', '=', 'course_levels_lang.level_id')
                    ->where('course_levels_lang.lang_id', $language);
            })
            ->leftJoin('courses_lang', function ($join) use ($language) {
                $join->on('course_levels.course_id', '=', 'courses_lang.course_id')
                    ->where('courses_lang.lang_id', $language);
            })
            ->where('course_levels.level_id', $group->level_id)
            ->first(['course_levels_lang.level_name', 'courses_lang.course_name']);

        $mentor = User::find($group->mentor_id);
        $school = DB::table('schools')->where('school_id', $group->school_id)->first(['school_domain', 'school_name']);

        // Ученик уже вошёл — подскажем, что делать: присоединиться или он уже в группе
        $user = auth('sanctum')->user();
        $state = null;
        if ($user) {
            if ((int) $user->school_id !== (int) $group->school_id) {
                $state = 'other_school';
            } elseif ($this->invites->isMember($group->group_id, $user->user_id)) {
                $state = 'member';
            } elseif (!$user->hasRole('learner')) {
                $state = 'not_learner';
            } else {
                $otherGroup = $this->invites->otherLevelGroup($group, $user->user_id);
                $state = $otherGroup ? 'other_group' : 'can_join';
            }
        }

        return response()->json([
            'group_name' => $group->group_name,
            'level_name' => $level->level_name ?? null,
            'course_name' => $level->course_name ?? null,
            'mentor' => $mentor ? $mentor->only(['first_name', 'last_name', 'avatar']) : null,
            'school_domain' => $school->school_domain ?? null,
            'school_name' => $school->school_name ?? null,
            'state' => $state,
            'other_group' => isset($otherGroup) ? $otherGroup : null,
        ], 200);
    }

    /** Вошедший ученик присоединяется к группе по ссылке */
    public function join(Request $request)
    {
        $user = auth()->user();

        $result = DB::transaction(function () use ($request, $user) {
            $group = $this->invites->findByToken($request->token, $user->school_id);
            if (!$group) {
                return response()->json(['reason' => 'invalid', 'message' => trans('auth.invite_invalid')], 404);
            }

            // Блокируем строку группы: двойной клик не добавит ученика дважды
            DB::table('groups')->where('group_id', $group->group_id)->lockForUpdate()->first();

            if ($this->invites->isMember($group->group_id, $user->user_id)) {
                return response()->json(['reason' => 'member'], 200);
            }

            if (!$user->hasRole('learner')) {
                return response()->json(['reason' => 'not_learner', 'message' => trans('auth.invite_not_learner')], 403);
            }

            $otherGroup = $this->invites->otherLevelGroup($group, $user->user_id);
            if ($otherGroup) {
                return response()->json([
                    'reason' => 'other_group',
                    'message' => trans('auth.invite_other_group', ['group' => $otherGroup]),
                ], 422);
            }

            $this->invites->join($group, $user);

            return response()->json(['reason' => 'joined', 'group_name' => $group->group_name], 200);
        });

        return $result;
    }

    /** Группа, ссылкой которой пользователь может управлять; иначе — ответ с ошибкой */
    protected function manageableGroup($groupId)
    {
        $group = $this->invites->findGroup($groupId);

        if (!$group || (int) $group->status_type_id === GroupStatus::removedId()) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if (!$this->invites->canManage(auth()->user(), $group)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        // Архивная группа учеников не принимает
        if ((int) $group->status_type_id !== GroupStatus::ACTIVE) {
            return response()->json(['message' => trans('auth.group_is_archived')], 409);
        }

        return $group;
    }
}
