<?php

namespace App\Services;

use App\Models\BoughtLesson;
use App\Models\Conference;
use App\Models\GroupMember;
use App\Models\User;
use App\Models\UserOperation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ссылка-приглашение в группу (многоразовая).
 *
 * Персонал копирует ссылку в окне группы и отправляет будущему ученику. Тот
 * регистрируется по ней в школе и сразу попадает в группу; уже
 * зарегистрированный ученик входит и нажимает «Присоединиться».
 *
 * Ссылкой управляют суперадмин, владелец и администратор школы, а учитель —
 * только своей группы. Код хранится в groups.invite_token; NULL — выключено
 */
class GroupInvite
{
    const MANAGER_ROLES = ['super_admin', 'school_owner', 'school_admin'];

    /** Может ли пользователь видеть и менять ссылку группы ($group: group_id, mentor_id, school_id) */
    public function canManage(?User $user, $group): bool
    {
        if (!$user || !$group) {
            return false;
        }

        if ($user->hasRole('super_admin')) {
            return true;
        }

        if ((int) $group->school_id !== (int) $user->school_id) {
            return false;
        }

        if ($user->hasRole(['school_owner', 'school_admin'])) {
            return true;
        }

        return $user->hasRole('mentor') && (int) $group->mentor_id === (int) $user->user_id;
    }

    /** Группа с полями для проверок: школа — школа её учителя */
    public function findGroup($groupId)
    {
        return DB::table('groups')
            ->leftJoin('users as mentor', 'mentor.user_id', '=', 'groups.mentor_id')
            ->where('groups.group_id', $groupId)
            ->first([
                'groups.group_id',
                'groups.group_name',
                'groups.level_id',
                'groups.mentor_id',
                'groups.status_type_id',
                'groups.first_lesson_free',
                'groups.invite_token',
                'mentor.school_id',
            ]);
    }

    /**
     * Действующее приглашение по коду: группа активна (не в архиве и не удалена).
     * $schoolId — приглашение должно быть в эту школу
     */
    public function findByToken($token, $schoolId = null)
    {
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9]{20,64}$/', $token)) {
            return null;
        }

        $group = DB::table('groups')
            ->leftJoin('users as mentor', 'mentor.user_id', '=', 'groups.mentor_id')
            ->where('groups.invite_token', $token)
            ->where('groups.status_type_id', GroupStatus::ACTIVE)
            ->first([
                'groups.group_id',
                'groups.group_name',
                'groups.level_id',
                'groups.mentor_id',
                'groups.first_lesson_free',
                'mentor.school_id',
            ]);

        if (!$group || ($schoolId !== null && (int) $group->school_id !== (int) $schoolId)) {
            return null;
        }

        return $group;
    }

    /** Новый код (старая ссылка перестаёт работать) */
    public function refresh($groupId): string
    {
        do {
            $token = Str::random(32);
        } while (DB::table('groups')->where('invite_token', $token)->exists());

        DB::table('groups')->where('group_id', $groupId)->update([
            'invite_token' => $token,
            'updated_at' => now(),
        ]);

        return $token;
    }

    public function disable($groupId): void
    {
        DB::table('groups')->where('group_id', $groupId)->update([
            'invite_token' => null,
            'updated_at' => now(),
        ]);
    }

    /** Ученик уже активный участник этой группы */
    public function isMember($groupId, $userId): bool
    {
        return GroupMember::where('group_id', $groupId)
            ->where('member_id', $userId)
            ->where('status_type_id', GroupStatus::ACTIVE)
            ->exists();
    }

    /** Название другой активной группы того же уровня, где уже учится ученик */
    public function otherLevelGroup($group, $userId): ?string
    {
        return GroupMember::join('groups', 'group_members.group_id', '=', 'groups.group_id')
            ->where('group_members.status_type_id', GroupStatus::ACTIVE)
            ->where('group_members.member_id', $userId)
            ->where('groups.level_id', $group->level_id)
            ->where('groups.group_id', '!=', $group->group_id)
            ->value('groups.group_name');
    }

    /**
     * Добавить ученика в группу по ссылке: участник, бесплатный первый урок
     * (если включён у группы), запись в журнале операций и уведомления.
     * Вызывается внутри транзакции
     */
    public function join($group, User $learner): void
    {
        $member = new GroupMember();
        $member->group_id = $group->group_id;
        $member->member_id = $learner->user_id;
        $member->status_type_id = GroupStatus::ACTIVE;
        $member->save();

        if ((int) $group->first_lesson_free === 1) {
            $this->grantFirstFreeLesson($group->group_id, [$learner->user_id], $learner->user_id);
        }

        $learnerName = trim($learner->last_name . ' ' . $learner->first_name);

        $operation = new UserOperation();
        $operation->operator_id = $learner->user_id;
        $operation->operation_type_id = 4;
        $operation->description = "<p><span>Название группы:</span> <b>" . e($group->group_name) . "</b></p>
            <p><span>Новые участники:</span> <b>" . e($learnerName) . "</b></p>
            <p><span>Способ:</span> <b>по ссылке-приглашению</b></p>";
        $operation->save();

        $mentor = User::find($group->mentor_id);
        $levelName = DB::table('course_levels_lang')
            ->join('languages', 'languages.lang_id', '=', 'course_levels_lang.lang_id')
            ->where('course_levels_lang.level_id', $group->level_id)
            ->where('languages.lang_id', \App\Models\Language::forLocale(app()->getLocale())->lang_id)
            ->value('course_levels_lang.level_name')
            ?? DB::table('course_levels_lang')->where('level_id', $group->level_id)->value('level_name');

        $notifications = app(NotificationService::class);

        // Ученику — «вас добавили в группу»
        $notifications->send(
            [$learner->user_id],
            'group_added',
            [
                'group' => $group->group_name,
                'level' => $levelName,
                'mentor' => $mentor ? trim($mentor->last_name . ' ' . $mentor->first_name) : '',
            ],
            '/dashboard/schedule'
        );

        // Учителю, владельцу и администраторам — «присоединился по ссылке»
        $notifications->send(
            array_merge([$group->mentor_id], $notifications->schoolManagerIds($group->school_id)),
            'group_joined_by_invite',
            ['group' => $group->group_name, 'learner' => $learnerName],
            '/dashboard/users-groups',
            $learner->user_id
        );
    }

    /**
     * «Первый урок бесплатно»: ближайший урок группы, который ещё НЕ ЗАКОНЧИЛСЯ.
     * Раньше брался урок, который ещё не начался: если группу создавали во время
     * первого урока (или после него в тот же день), бесплатным становился второй,
     * и в идущий урок ученика не пускало («Доступ разрешён только когда…»).
     *
     * Выдаём только тем, у кого среди уроков группы ещё нет бесплатного, —
     * повторное сохранение группы не раздаёт новые бесплатные уроки
     */
    public function grantFirstFreeLesson($groupId, array $memberIds, $initiatorId): void
    {
        $firstConference = Conference::where('group_id', $groupId)
            ->where('end_time', '>', now())
            ->orderBy('start_time', 'asc')
            ->first();

        if (!$firstConference || empty($memberIds)) {
            return;
        }

        $groupLessonIds = Conference::where('group_id', $groupId)->pluck('lesson_id');

        foreach (array_unique($memberIds) as $memberId) {
            $hasFree = BoughtLesson::where('learner_id', $memberId)
                ->whereIn('lesson_id', $groupLessonIds)
                ->where('is_free', 1)
                ->exists();

            $alreadyHasLesson = BoughtLesson::where('learner_id', $memberId)
                ->where('lesson_id', $firstConference->lesson_id)
                ->exists();

            if ($hasFree || $alreadyHasLesson) {
                continue;
            }

            BoughtLesson::create([
                'learner_id' => $memberId,
                'lesson_id' => $firstConference->lesson_id,
                'iniciator_id' => $initiatorId,
                'is_free' => 1,
            ]);
        }
    }
}
