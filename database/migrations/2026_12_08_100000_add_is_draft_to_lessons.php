<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Черновик урока: виден только тем, кто редактирует курс; в расписание,
// последовательность уроков и прогресс не попадает. Так создаётся урок,
// сгенерированный ИИ, — методист проверяет и публикует его сам
class AddIsDraftToLessons extends Migration
{
    public function up()
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->boolean('is_draft')->default(false)->after('show_status_id');
        });
    }

    public function down()
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn('is_draft');
        });
    }
}
