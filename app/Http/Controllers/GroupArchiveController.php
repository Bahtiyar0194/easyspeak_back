<?php

namespace App\Http\Controllers;

use App\Services\GroupStatus;
use DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Архив и удаление групп.
 *
 * В архив (и обратно): суперадмин, владелец и администратор школы.
 *  - будущие уроки группы удаляются из расписания, прошедшие остаются;
 *  - ученики группы теряют доступ к уровню курса (если нет другой активной группы).
 *
 * Удалить: суперадмин и владелец школы, только группу из архива.
 * Удаление мягкое: группа и её участники получают статус «Удален» (removed)
 * и пропадают из списков, карточки и расписания. Записи, прошедшие уроки,
 * оплаты и результаты учеников остаются в базе
 */
class GroupArchiveController extends Controller
{
    const ARCHIVE_ROLES = ['super_admin', 'school_owner', 'school_admin'];
    const DELETE_ROLES = ['super_admin', 'school_owner'];

    public function __construct(Request $request)
    {
        app()->setLocale($request->header('Accept-Language'));
    }

    public function archive(Request $request)
    {
        $group = $this->findGroup($request->group_id, self::ARCHIVE_ROLES);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        if ((int) $group->status_type_id === GroupStatus::archivedId()) {
            return response()->json(['message' => 'Already archived'], 409);
        }

        $removedLessons = 0;
        DB::transaction(function () use ($group, &$removedLessons) {
            // Ещё не начавшиеся уроки — из расписания (и без напоминаний)
            $removedLessons = DB::table('conferences')
                ->where('group_id', $group->group_id)
                ->where('start_time', '>', now())
                ->delete();

            // Участники — в архив: проверки доступа смотрят на активных участников
            DB::table('group_members')
                ->where('group_id', $group->group_id)
                ->where('status_type_id', GroupStatus::ACTIVE)
                ->update(['status_type_id' => GroupStatus::archivedId(), 'updated_at' => now()]);

            DB::table('groups')
                ->where('group_id', $group->group_id)
                ->update(['status_type_id' => GroupStatus::archivedId(), 'updated_at' => now()]);
        });

        return response()->json(['removed_lessons' => $removedLessons], 200);
    }

    /** Вернуть из архива: группа и её участники снова активны (уроки назначаются заново) */
    public function restore(Request $request)
    {
        $group = $this->findGroup($request->group_id, self::ARCHIVE_ROLES);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        if ((int) $group->status_type_id !== GroupStatus::archivedId()) {
            return response()->json(['message' => 'Not archived'], 409);
        }

        DB::transaction(function () use ($group) {
            DB::table('group_members')
                ->where('group_id', $group->group_id)
                ->where('status_type_id', GroupStatus::archivedId())
                ->update(['status_type_id' => GroupStatus::ACTIVE, 'updated_at' => now()]);

            DB::table('groups')
                ->where('group_id', $group->group_id)
                ->update(['status_type_id' => GroupStatus::ACTIVE, 'updated_at' => now()]);
        });

        return response()->json('success', 200);
    }

    /** Удалить навсегда — только из архива */
    public function destroy(Request $request)
    {
        $group = $this->findGroup($request->group_id, self::DELETE_ROLES);
        if ($group instanceof JsonResponse) {
            return $group;
        }
        if ((int) $group->status_type_id !== GroupStatus::archivedId()) {
            return response()->json(['reason' => 'not_archived'], 409);
        }

        // Мягкое удаление: статус «Удален», записи и история остаются
        DB::transaction(function () use ($group) {
            DB::table('group_members')
                ->where('group_id', $group->group_id)
                ->where('status_type_id', GroupStatus::archivedId())
                ->update(['status_type_id' => GroupStatus::removedId(), 'updated_at' => now()]);

            DB::table('groups')
                ->where('group_id', $group->group_id)
                ->update(['status_type_id' => GroupStatus::removedId(), 'updated_at' => now()]);
        });

        return response()->json('success', 200);
    }

    /**
     * Группа школы пользователя (школа группы — школа её учителя) при нужной
     * роли; иначе — ответ с ошибкой
     */
    protected function findGroup($groupId, array $roles)
    {
        $user = auth()->user();
        if (!$user || !$user->hasRole($roles)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $group = DB::table('groups')
            ->leftJoin('users as mentor', 'mentor.user_id', '=', 'groups.mentor_id')
            ->where('groups.group_id', $groupId)
            ->first(['groups.group_id', 'groups.status_type_id', 'mentor.school_id']);

        // Удалённая группа для всех как будто не существует
        if (!$group || (int) $group->status_type_id === GroupStatus::removedId()) {
            return response()->json(['message' => 'Not found'], 404);
        }
        if (!$user->hasRole('super_admin') && (int) $group->school_id !== (int) $user->school_id) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return $group;
    }
}
