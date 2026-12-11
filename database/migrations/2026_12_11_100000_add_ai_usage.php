<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Учёт расходов на ИИ и лимит уроков с ИИ по тарифу.
 * ai_usage — одна строка на каждый вызов ИИ (App\Services\AiUsage)
 */
class AddAiUsage extends Migration
{
    // Уроков с ИИ в месяц по числу пользователей тарифа
    const LIMITS = [50 => 20, 100 => 40, 200 => 80, 300 => 150];

    public function up()
    {
        Schema::create('ai_usage', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('school_id')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            // Функция: ai_lesson_plan, speaky, tts, translate…
            $table->string('feature', 40);
            // openai / elevenlabs / gemini
            $table->string('service', 20);
            $table->string('model', 64)->nullable();
            // Токены (OpenAI, Gemini), символы (озвучка), картинки
            $table->unsignedInteger('input_units')->default(0);
            $table->unsignedInteger('output_units')->default(0);
            $table->string('unit', 12)->default('tokens');
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['school_id', 'created_at']);
            $table->index(['created_at', 'feature']);
        });

        Schema::table('types_of_subscription_plans', function (Blueprint $table) {
            $table->unsignedInteger('ai_lessons_per_month')->default(0)->after('users_count');
        });

        foreach (self::LIMITS as $users => $lessons) {
            DB::table('types_of_subscription_plans')
                ->where('users_count', $users)
                ->update(['ai_lessons_per_month' => $lessons]);
        }
    }

    public function down()
    {
        Schema::table('types_of_subscription_plans', function (Blueprint $table) {
            $table->dropColumn('ai_lessons_per_month');
        });
        Schema::dropIfExists('ai_usage');
    }
}
