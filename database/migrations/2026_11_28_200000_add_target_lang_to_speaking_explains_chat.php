<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Speaky говорит на изучаемом языке, который ученик выбрал из своих курсов.
 * История чата — отдельно по каждому языку. Прежние сообщения — английский
 */
class AddTargetLangToSpeakingExplainsChat extends Migration
{
    public function up()
    {
        Schema::table('speaking_explains_chat', function (Blueprint $table) {
            $table->string('target_lang', 10)->default('en')->after('user_id');
            $table->index(['user_id', 'target_lang']);
        });
    }

    public function down()
    {
        Schema::table('speaking_explains_chat', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'target_lang']);
            $table->dropColumn('target_lang');
        });
    }
}
