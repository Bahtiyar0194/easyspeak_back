<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Что Speaky узнал об ученике (по каждому изучаемому языку): имя, уровень,
 * интересы. В запрос к ИИ уходят только последние сообщения — без этого
 * Speaky через десяток реплик снова спрашивал уровень и имя
 */
class CreateSpeakingProfilesTable extends Migration
{
    public function up()
    {
        Schema::create('speaking_profiles', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->string('target_lang', 10)->default('en');
            $table->string('name', 100)->nullable();
            $table->string('level', 50)->nullable();
            $table->string('interests', 500)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'target_lang']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('speaking_profiles');
    }
}
