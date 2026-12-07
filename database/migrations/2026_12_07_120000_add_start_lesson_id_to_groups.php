<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Урок, с которого начинается расписание группы (NULL — с первого урока уровня).
 * Уроки уровня до него в расписание не попадают, ученику они открыты как
 * пройденные, а прогресс по программе в сводке группы считается от него
 */
class AddStartLessonIdToGroups extends Migration
{
    public function up()
    {
        DB::statement("ALTER TABLE `groups` ADD start_lesson_id INT UNSIGNED NULL DEFAULT NULL AFTER level_id");
    }

    public function down()
    {
        DB::statement("ALTER TABLE `groups` DROP COLUMN start_lesson_id");
    }
}
