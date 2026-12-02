<?php

namespace App\Services;

// Куда можно вернуть человека после входа через Google/Telegram.
// К адресу дописывается одноразовый код входа, поэтому чужой адрес
// заменяем на главный домен — иначе код уйдёт на чужой сайт
class ReturnUrl
{
    const FALLBACK = 'https://easyspeak.kz';

    // Основной домен; его поддомены — кабинеты школ.
    // Свои домены школ (когда появятся) добавлять сюда или проверять по таблице schools
    const DOMAINS = ['easyspeak.kz'];

    // Возвращает только origin (схема, хост, порт) разрешённого адреса
    public static function safe($url): string
    {
        $parts = is_string($url) ? parse_url($url) : false;

        if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            return self::FALLBACK;
        }

        $host = strtolower($parts['host']);

        if (!self::allowedHost($host)) {
            return self::FALLBACK;
        }

        return $parts['scheme'] . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private static function allowedHost(string $host): bool
    {
        foreach (self::DOMAINS as $domain) {
            if ($host === $domain || self::endsWith($host, '.' . $domain)) {
                return true;
            }
        }

        // localhost — только для разработки
        if (!app()->environment('production')) {
            return $host === 'localhost' || self::endsWith($host, '.localhost');
        }

        return false;
    }

    private static function endsWith(string $haystack, string $needle): bool
    {
        return substr($haystack, -strlen($needle)) === $needle;
    }
}
