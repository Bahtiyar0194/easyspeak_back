<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Языки сайта (kk, ru, en, uz, ky). У справочников есть строки *_lang на
 * каждом; у содержимого курса — тоже (на языках, которых нет в курсе, —
 * запасные копии, см. App\Services\ContentLanguages)
 */
class Language extends Model
{
    use HasFactory;
    protected $table = 'languages';
    protected $primaryKey = 'lang_id';

    protected static $cache = [];

    /** Строка languages для языка интерфейса; неизвестный язык — русский */
    public static function forLocale(?string $tag): self
    {
        $tag = $tag ?: app()->getLocale();
        if (!isset(self::$cache[$tag])) {
            self::$cache[$tag] = self::where('lang_tag', $tag)->first()
                ?? self::where('lang_tag', config('app.fallback_locale', 'ru'))->firstOrFail();
        }

        return self::$cache[$tag];
    }
}
