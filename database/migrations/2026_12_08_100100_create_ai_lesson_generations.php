<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Генерация урока ИИ: бриф, утверждённый план и ход создания (для полосы
// прогресса на фронте). Урок появляется, когда генерация его создала
class CreateAiLessonGenerations extends Migration
{
    public function up()
    {
        Schema::create('ai_lesson_generations', function (Blueprint $table) {
            $table->increments('generation_id');
            $table->uuid('uuid')->unique();
            $table->integer('section_id')->unsigned();
            $table->integer('user_id')->unsigned();
            $table->integer('lesson_id')->unsigned()->nullable();
            $table->json('brief');
            $table->json('plan');
            $table->string('status', 20)->default('pending'); // pending | running | done | failed
            $table->unsignedSmallInteger('progress')->default(0);
            $table->unsignedSmallInteger('total')->default(0);
            $table->string('step', 191)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->foreign('section_id')->references('section_id')->on('course_sections')->onDelete('cascade');
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->foreign('lesson_id')->references('lesson_id')->on('lessons')->onDelete('set null');
        });
    }

    public function down()
    {
        Schema::dropIfExists('ai_lesson_generations');
    }
}
