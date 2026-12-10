<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;

/**
 * Язык интерфейса из Accept-Language (kk, ru, en, uz, ky). Браузерное
 * «en-US,en;q=0.9» или неизвестный язык сводится к одному из config('app.locales'),
 * иначе — app.locale. Заголовок перезаписывается, поэтому контроллеры,
 * которые читают его сами, получают уже чистое значение.
 * Переводы содержимого курса — см. App\Services\ContentLanguages
 */
class SetLocale
{
    public function handle(Request $request, Closure $next)
    {
        $locale = self::normalize($request->header('Accept-Language'));

        $request->headers->set('Accept-Language', $locale);
        app()->setLocale($locale);
        Carbon::setLocale($locale);

        return $next($request);
    }

    public static function normalize(?string $header): string
    {
        $supported = config('app.locales', ['ru']);

        foreach (explode(',', (string) $header) as $part) {
            $tag = strtolower(substr(trim(explode(';', $part)[0]), 0, 2));
            if (in_array($tag, $supported, true)) {
                return $tag;
            }
        }

        return config('app.locale', 'ru');
    }
}
