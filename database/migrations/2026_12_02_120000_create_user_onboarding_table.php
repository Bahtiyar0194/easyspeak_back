<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Страница «Помощь»: какие пошаговые инструкции пользователь уже прошёл
 * (key = tour:<имя инструкции>)
 */
class CreateUserOnboardingTable extends Migration
{
    public function up()
    {
        Schema::create('user_onboarding', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->string('key', 50);
            $table->timestamps();
            $table->unique(['user_id', 'key']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('user_onboarding');
    }
}
