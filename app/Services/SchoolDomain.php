<?php

namespace App\Services;

use App\Models\School;

/**
 * Доменное имя школы (адрес вида domain.easyspeak.kz).
 * Репетитору оно создаётся автоматически из фамилии и имени
 */
class SchoolDomain
{
    const MAX_LENGTH = 20;

    /** Адреса, которые заняты платформой */
    const RESERVED = ['ai', 'www', 'api', 'app', 'admin', 'mail', 'help', 'support', 'blog', 'static', 'cdn', 'test', 'dev'];

    const TRANSLIT = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
        'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        // казахские буквы
        'ә' => 'a', 'ғ' => 'g', 'қ' => 'k', 'ң' => 'n', 'ө' => 'o', 'ұ' => 'u', 'ү' => 'u',
        'һ' => 'h', 'і' => 'i',
    ];

    /** Латиница из любого имени: только a-z */
    public static function slug(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, self::TRANSLIT);

        return preg_replace('/[^a-z]/', '', $text);
    }

    /**
     * Свободный домен из фамилии и имени: nurlanovaaigerim, если занят —
     * nurlanovaaigerim2, 3…
     */
    public static function forTutor(string $firstName, string $lastName): string
    {
        $base = self::slug($lastName . $firstName);
        if (strlen($base) < 3) {
            $base = 'tutor' . $base;
        }
        $base = substr($base, 0, self::MAX_LENGTH);

        if (self::isFree($base)) {
            return $base;
        }

        for ($i = 2; $i < 10000; $i++) {
            $suffix = (string) $i;
            $candidate = substr($base, 0, self::MAX_LENGTH - strlen($suffix)) . $suffix;
            if (self::isFree($candidate)) {
                return $candidate;
            }
        }

        // Практически недостижимо: случайный хвост
        return substr($base, 0, self::MAX_LENGTH - 6) . random_int(100000, 999999);
    }

    public static function isFree(string $domain): bool
    {
        return !in_array($domain, self::RESERVED, true)
            && !School::where('school_domain', $domain)->exists();
    }
}
