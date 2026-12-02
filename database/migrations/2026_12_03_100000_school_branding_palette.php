<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Оформление школы: палитра и шрифты, которые реально можно выбрать.
// - Цвета: убираем те, на которых белый текст кнопок не читается (yellow, lime,
//   amber), дубль фирменного синего (blue) и red — он сливается с цветом ошибок.
// - Шрифты: Euclid и Gilroy платные, вместо них бесплатные Google Fonts
//   с поддержкой казахских букв. По умолчанию Roboto — как сейчас выглядит кабинет.
class SchoolBrandingPalette extends Migration
{
    const HIDDEN_COLORS = ['yellow', 'lime', 'amber', 'blue', 'red'];
    const HIDDEN_FONTS = ['euclid', 'gilroy'];
    const NEW_FONTS = [
        'Inter' => 'inter',
        'Nunito' => 'nunito',
        'Rubik' => 'rubik',
        'PT Sans' => 'ptsans',
    ];

    public function up()
    {
        $now = now();

        DB::table('colors')->whereIn('color_class', self::HIDDEN_COLORS)->update(['show_status_id' => 2]);
        DB::table('fonts')->whereIn('font_class', self::HIDDEN_FONTS)->update(['show_status_id' => 2]);

        foreach (self::NEW_FONTS as $name => $class) {
            if (!DB::table('fonts')->where('font_class', $class)->exists()) {
                DB::table('fonts')->insert([
                    'font_name' => $name,
                    'font_class' => $class,
                    'show_status_id' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $accent = DB::table('colors')->where('color_class', 'accent')->value('color_id');
        $roboto = DB::table('fonts')->where('font_class', 'roboto')->value('font_id');
        $hiddenColors = DB::table('colors')->whereIn('color_class', self::HIDDEN_COLORS)->pluck('color_id');
        $hiddenFonts = DB::table('fonts')->whereIn('font_class', self::HIDDEN_FONTS)->pluck('font_id');

        DB::table('schools')->whereIn('color_id', $hiddenColors)->update(['color_id' => $accent]);
        DB::table('schools')->whereIn('title_font_id', $hiddenFonts)->update(['title_font_id' => $roboto]);
        DB::table('schools')->whereIn('body_font_id', $hiddenFonts)->update(['body_font_id' => $roboto]);

        DB::statement('ALTER TABLE schools ALTER title_font_id SET DEFAULT ' . (int) $roboto);
        DB::statement('ALTER TABLE schools ALTER body_font_id SET DEFAULT ' . (int) $roboto);
    }

    public function down()
    {
        $euclid = DB::table('fonts')->where('font_class', 'euclid')->value('font_id');
        $roboto = DB::table('fonts')->where('font_class', 'roboto')->value('font_id');
        $newFonts = DB::table('fonts')->whereIn('font_class', array_values(self::NEW_FONTS))->pluck('font_id');

        DB::table('schools')->whereIn('title_font_id', $newFonts)->update(['title_font_id' => $roboto]);
        DB::table('schools')->whereIn('body_font_id', $newFonts)->update(['body_font_id' => $roboto]);
        DB::table('fonts')->whereIn('font_id', $newFonts)->delete();

        DB::table('colors')->whereIn('color_class', self::HIDDEN_COLORS)->update(['show_status_id' => 1]);
        DB::table('fonts')->whereIn('font_class', self::HIDDEN_FONTS)->update(['show_status_id' => 1]);

        DB::statement('ALTER TABLE schools ALTER title_font_id SET DEFAULT ' . (int) $euclid);
        DB::statement('ALTER TABLE schools ALTER body_font_id SET DEFAULT ' . (int) $euclid);
    }
}
