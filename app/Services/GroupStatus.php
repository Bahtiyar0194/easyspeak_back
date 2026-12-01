<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Статусы группы и её участников: активна (1) / в архиве (archived) / удалена (removed).
 *
 * В архиве у группы и у её участников статус «archived». Все проверки доступа
 * ученика смотрят на «участник активен» (group_members.status_type_id = 1),
 * поэтому архивация сразу закрывает ученикам доступ, а возврат — открывает.
 *
 * Удаление мягкое: группа и участники получают статус «removed» и пропадают
 * из списков, карточки и расписания; записи и история уроков остаются в базе
 */
class GroupStatus
{
    const ACTIVE = 1;

    protected static $ids = [];

    protected static function idOf(string $slug): int
    {
        if (!isset(static::$ids[$slug])) {
            static::$ids[$slug] = (int) DB::table('types_of_status')
                ->where('status_type_slug', $slug)
                ->value('status_type_id');
        }
        return static::$ids[$slug];
    }

    public static function archivedId(): int
    {
        return static::idOf('archived');
    }

    /** «Удален» (types_of_status.removed, id 15) — мягкое удаление группы */
    public static function removedId(): int
    {
        return static::idOf('removed');
    }

    /** Статусы участников, которые показываются в составе группы (активные и архивные) */
    public static function memberStatuses(): array
    {
        return [self::ACTIVE, static::archivedId()];
    }
}
