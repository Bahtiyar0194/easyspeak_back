<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Школа скрыла курсы EasySpeak: её сотрудники и ученики видят только курсы
 * своей школы. Слова, фразы и файлы EasySpeak школа по-прежнему может брать
 * в свои задания. Включить нельзя, пока на курсах EasySpeak есть активные группы
 */
class AddHidePlatformCoursesToSchoolsTable extends Migration
{
    public function up()
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->boolean('hide_platform_courses')->default(0)->after('status_type_id');
        });
    }

    public function down()
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('hide_platform_courses');
        });
    }
}
