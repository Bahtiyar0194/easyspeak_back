<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Репетитор — школа из одного человека (is_tutor = 1): курсы, группы,
 * расписание и подписка работают так же, как у школы. При регистрации
 * репетитор не указывает БИН и адрес — эти поля становятся необязательными
 */
class AddIsTutorToSchools extends Migration
{
    public function up()
    {
        DB::statement("ALTER TABLE schools ADD is_tutor TINYINT(1) NOT NULL DEFAULT 0 AFTER school_type_id");
        DB::statement("ALTER TABLE schools MODIFY bin VARCHAR(255) NULL");
        DB::statement("ALTER TABLE schools MODIFY street VARCHAR(255) NULL");
        DB::statement("ALTER TABLE schools MODIFY house VARCHAR(255) NULL");
    }

    public function down()
    {
        DB::table('schools')->whereNull('bin')->update(['bin' => '']);
        DB::table('schools')->whereNull('street')->update(['street' => '']);
        DB::table('schools')->whereNull('house')->update(['house' => '']);
        DB::statement("ALTER TABLE schools MODIFY bin VARCHAR(255) NOT NULL");
        DB::statement("ALTER TABLE schools MODIFY street VARCHAR(255) NOT NULL");
        DB::statement("ALTER TABLE schools MODIFY house VARCHAR(255) NOT NULL");
        DB::statement("ALTER TABLE schools DROP COLUMN is_tutor");
    }
}
