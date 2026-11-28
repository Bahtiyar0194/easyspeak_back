<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Изучаемый язык курса (код ISO 639-1, список — config/course_languages.php).
 * Существующие курсы — английский
 */
class AddTargetLangToCoursesTable extends Migration
{
    public function up()
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->string('target_lang', 10)->default('en')->after('course_name_slug');
        });

        DB::table('courses')->update(['target_lang' => 'en']);
    }

    public function down()
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('target_lang');
        });
    }
}
