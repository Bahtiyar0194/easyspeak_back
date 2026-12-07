<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ссылка-приглашение в группу: по ней будущий ученик регистрируется в школе
 * и сразу попадает в группу. Ссылка многоразовая; NULL — приглашение выключено.
 * «Обновить ссылку» выдаёт новый код, и старая ссылка перестаёт работать
 */
class AddInviteTokenToGroups extends Migration
{
    public function up()
    {
        DB::statement("ALTER TABLE `groups` ADD invite_token VARCHAR(64) NULL DEFAULT NULL AFTER all_lessons_is_conference");
        DB::statement("ALTER TABLE `groups` ADD UNIQUE INDEX groups_invite_token_unique (invite_token)");
    }

    public function down()
    {
        DB::statement("ALTER TABLE `groups` DROP INDEX groups_invite_token_unique");
        DB::statement("ALTER TABLE `groups` DROP COLUMN invite_token");
    }
}
