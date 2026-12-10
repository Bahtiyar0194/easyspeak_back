<?php

use App\Services\ContentLanguages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Языки en, uz, ky; языки перевода курса; запасные строки переводов
 * (см. App\Services\ContentLanguages); перевод справочников на новые языки
 */
class AddCourseLanguages extends Migration
{
    // Справочники: таблица → [внешний ключ, текстовые колонки]
    const REFERENCE = [
        'locations_lang' => ['location_id', ['location_name']],
        'payment_methods_lang' => ['payment_method_id', ['payment_method_name']],
        'quiz_levels_lang' => ['quiz_level_id', ['quiz_level_name', 'current_level_recommendation', 'next_level_recommendation']],
        'show_status_lang' => ['show_status_id', ['show_status_name']],
        'types_of_lessons_lang' => ['lesson_type_id', ['lesson_type_name']],
        'types_of_locations_lang' => ['location_type_id', ['location_type_name']],
        'types_of_materials_lang' => ['material_type_id', ['material_type_name']],
        'types_of_operations_lang' => ['operation_type_id', ['operation_type_name']],
        'types_of_requests_lang' => ['request_type_id', ['request_type_name']],
        'types_of_schools_lang' => ['school_type_id', ['school_type_name']],
        'types_of_status_lang' => ['status_type_id', ['status_type_name']],
        'types_of_subscription_plans_lang' => ['subscription_plan_id', ['subscription_plan_name']],
        'types_of_tasks_lang' => ['task_type_id', ['task_type_name']],
        'types_of_user_roles_lang' => ['role_type_id', ['user_role_type_name']],
    ];

    const NEW_LANGUAGES = [
        ['lang_tag' => 'en', 'lang_name' => 'English', 'flag_img' => 'en.svg'],
        ['lang_tag' => 'uz', 'lang_name' => "O'zbekcha", 'flag_img' => 'uz.svg'],
        ['lang_tag' => 'ky', 'lang_name' => 'Кыргызча', 'flag_img' => 'ky.svg'],
    ];

    public function up()
    {
        foreach (self::NEW_LANGUAGES as $lang) {
            if (!DB::table('languages')->where('lang_tag', $lang['lang_tag'])->exists()) {
                DB::table('languages')->insert($lang);
            }
        }

        Schema::create('course_languages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('course_id')->index();
            $table->unsignedBigInteger('lang_id');
            $table->unsignedInteger('sort_num')->default(0);
            $table->timestamps();
            $table->unique(['course_id', 'lang_id']);
        });

        foreach (array_keys(ContentLanguages::TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                // 1 — копия перевода для языка, которого нет в курсе
                $table->boolean('is_fallback')->default(0)->index();
            });
        }

        // Существующие курсы — на казахском и русском, как было
        $kk = DB::table('languages')->where('lang_tag', 'kk')->value('lang_id');
        $ru = DB::table('languages')->where('lang_tag', 'ru')->value('lang_id');
        foreach (DB::table('courses')->pluck('course_id') as $courseId) {
            foreach ([$kk, $ru] as $i => $langId) {
                DB::table('course_languages')->insert([
                    'course_id' => $courseId, 'lang_id' => $langId, 'sort_num' => $i + 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        $this->translateReference($ru);

        ContentLanguages::syncAll();
    }

    /** Справочники: перевод из database/data/reference_translations.json, иначе — русский текст */
    protected function translateReference($ruId): void
    {
        $data = json_decode(file_get_contents(database_path('data/reference_translations.json')), true);

        foreach (self::NEW_LANGUAGES as $lang) {
            $langId = DB::table('languages')->where('lang_tag', $lang['lang_tag'])->value('lang_id');
            $tr = $data[$lang['lang_tag']] ?? [];

            foreach (self::REFERENCE as $table => [$fk, $cols]) {
                $hasTimestamps = Schema::hasColumn($table, 'created_at');
                foreach (DB::table($table)->where('lang_id', $ruId)->get() as $row) {
                    if (DB::table($table)->where($fk, $row->$fk)->where('lang_id', $langId)->exists()) {
                        continue;
                    }
                    $insert = [$fk => $row->$fk, 'lang_id' => $langId];
                    foreach ($cols as $col) {
                        $insert[$col] = $tr["$table|{$row->$fk}|$col"] ?? $row->$col;
                    }
                    if ($hasTimestamps) {
                        $insert['created_at'] = now();
                        $insert['updated_at'] = now();
                    }
                    DB::table($table)->insert($insert);
                }
            }
        }
    }

    public function down()
    {
        $newIds = DB::table('languages')->whereIn('lang_tag', ['en', 'uz', 'ky'])->pluck('lang_id');

        foreach (array_keys(self::REFERENCE) as $table) {
            DB::table($table)->whereIn('lang_id', $newIds)->delete();
        }
        foreach (array_keys(ContentLanguages::TABLES) as $name) {
            // Переводы на новые языки и все запасные копии
            DB::table($name)->where(fn ($q) => $q->whereIn('lang_id', $newIds)->orWhere('is_fallback', 1))->delete();
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['is_fallback']);
                $table->dropColumn('is_fallback');
            });
        }
        Schema::dropIfExists('course_languages');
        DB::table('telegram_tokens')->whereIn('lang_id', $newIds)->update(['lang_id' => DB::table('languages')->where('lang_tag', 'ru')->value('lang_id')]);
        DB::table('users')->whereIn('lang_id', $newIds)->update(['lang_id' => DB::table('languages')->where('lang_tag', 'ru')->value('lang_id')]);
        DB::table('languages')->whereIn('lang_id', $newIds)->delete();
    }
}
