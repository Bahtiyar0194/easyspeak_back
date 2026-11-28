<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Черновик / опубликован. Черновик видят сотрудники школы курса (и суперадмин),
 * ученики — только опубликованный курс. Существующие курсы — опубликованы
 */
class AddIsPublishedToCoursesTable extends Migration
{
    public function up()
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->boolean('is_published')->default(1)->after('target_lang');
        });
    }

    public function down()
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('is_published');
        });
    }
}
