<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Статус «В архиве» — для групп и их участников (types_of_status.archived).
 * У групп раньше был только «Активен»; «Неактивен» в системе означает
 * «Аккаунт не активен» и для групп не подходит
 */
class AddArchivedStatusType extends Migration
{
    public function up()
    {
        $now = now();
        $id = DB::table('types_of_status')->where('status_type_slug', 'archived')->value('status_type_id');

        if (!$id) {
            $id = DB::table('types_of_status')->insertGetId([
                'status_type_slug' => 'archived',
                'color' => 'text-inactive',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $names = ['kk' => 'Мұрағатта', 'ru' => 'В архиве'];
        foreach (DB::table('languages')->get(['lang_id', 'lang_tag']) as $language) {
            DB::table('types_of_status_lang')->updateOrInsert(
                ['status_type_id' => $id, 'lang_id' => $language->lang_id],
                ['status_type_name' => $names[$language->lang_tag] ?? 'Archived', 'updated_at' => $now, 'created_at' => $now]
            );
        }
    }

    public function down()
    {
        $id = DB::table('types_of_status')->where('status_type_slug', 'archived')->value('status_type_id');
        if ($id) {
            DB::table('types_of_status_lang')->where('status_type_id', $id)->delete();
            DB::table('types_of_status')->where('status_type_id', $id)->delete();
        }
    }
}
