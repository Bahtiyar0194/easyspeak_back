<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Журнал вызовов ИИ (таблица ai_usage) со стоимостью по ценам из config/ai_usage.php.
 *
 * Функция (feature) задаётся вокруг вызова: AiUsage::during('speaky', fn () => …).
 * Пользователь — текущий; в фоновых задачах — AiUsage::actingAs($userId).
 * Ошибка записи никогда не ломает сам запрос к ИИ.
 */
class AiUsage
{
    /** Функции для отчётов (порядок показа) */
    const FEATURES = [
        'ai_lesson_plan', 'ai_lesson_regenerate', 'ai_lesson_topics', 'ai_lesson_create',
        'ai_lesson_images', 'ai_lesson_audio', 'tts', 'word_image', 'translate',
        'course_translate', 'speaky', 'speaky_audio', 'material_chat', 'material_chat_audio',
        'speech_to_text', 'answer_check',
    ];

    // Функции мастера уроков — для суточного потолка запросов
    const LESSON_REQUESTS = ['ai_lesson_plan', 'ai_lesson_regenerate', 'ai_lesson_topics'];

    /** @var string[] */
    protected static $features = [];
    /** @var int|null */
    protected static $userId = null;

    /** Выполнить $fn, записывая вызовы ИИ внутри как $feature */
    public static function during(string $feature, callable $fn)
    {
        static::$features[] = $feature;
        try {
            return $fn();
        } finally {
            array_pop(static::$features);
        }
    }

    /** Пользователь для записей без входа (очередь) */
    public static function actingAs(?int $userId): void
    {
        static::$userId = $userId;
    }

    protected static function feature(string $fallback): string
    {
        return end(static::$features) ?: $fallback;
    }

    /** Ответ chat/completions (или Responses API) OpenAI: токены из usage */
    public static function openaiChat($response, string $model, string $fallback = 'other'): void
    {
        if (!static::ok($response)) {
            return;
        }
        $usage = $response->json('usage') ?? [];
        static::tokens(
            'openai',
            $response->json('model') ?: $model,
            (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0),
            (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0),
            $fallback
        );
    }

    /** Ответ Gemini generateContent: токены из usageMetadata */
    public static function gemini($response, string $model, string $fallback = 'other'): void
    {
        if (!static::ok($response)) {
            return;
        }
        $usage = $response->json('usageMetadata') ?? [];
        static::tokens(
            'gemini',
            $model,
            (int) ($usage['promptTokenCount'] ?? 0),
            (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
            $fallback
        );
    }

    /** Картинка OpenAI: по токенам, если они есть, иначе по цене картинки */
    public static function openaiImage($response, string $model, string $fallback = 'word_image'): void
    {
        if (!static::ok($response)) {
            return;
        }
        $usage = $response->json('usage');
        if (is_array($usage) && isset($usage['output_tokens'])) {
            static::tokens('openai', $model, (int) ($usage['input_tokens'] ?? 0), (int) $usage['output_tokens'], $fallback);
            return;
        }
        static::write($fallback, 'openai', $model, 0, 1, 'image', (float) config("ai_usage.image.$model", 0));
    }

    /** Озвучка: стоимость по числу символов текста */
    public static function characters(string $service, ?string $model, string $text, string $fallback = 'tts'): void
    {
        $chars = mb_strlen($text);
        $price = (float) config('ai_usage.characters.' . ($model ?? ''), 0);
        static::write($fallback, $service, $model, $chars, 0, 'chars', $chars / 1000 * $price);
    }

    protected static function tokens(string $service, string $model, int $in, int $out, string $fallback): void
    {
        $price = static::tokenPrice($model);
        $cost = $price ? ($in * $price['input'] + $out * $price['output']) / 1000000 : 0;
        static::write($fallback, $service, $model, $in, $out, 'tokens', $cost);
    }

    /** Цена модели; версии с датой (gpt-4o-2024-08-06) — по базовому имени */
    protected static function tokenPrice(string $model): ?array
    {
        $prices = config('ai_usage.tokens', []);
        if (isset($prices[$model])) {
            return $prices[$model];
        }
        $base = preg_replace('/-\d{4}-\d{2}-\d{2}$/', '', $model);

        return $prices[$base] ?? null;
    }

    protected static function ok($response): bool
    {
        return $response instanceof \Illuminate\Http\Client\Response && $response->successful();
    }

    protected static function write(string $fallback, string $service, ?string $model, int $in, int $out, string $unit, float $cost): void
    {
        try {
            $userId = auth()->id() ?? static::$userId;
            $schoolId = $userId ? DB::table('users')->where('user_id', $userId)->value('school_id') : null;

            DB::table('ai_usage')->insert([
                'school_id' => $schoolId,
                'user_id' => $userId,
                'feature' => static::feature($fallback),
                'service' => $service,
                'model' => $model ? mb_substr($model, 0, 64) : null,
                'input_units' => $in,
                'output_units' => $out,
                'unit' => $unit,
                'cost_usd' => round($cost, 6),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('AI usage not recorded: ' . $e->getMessage());
        }
    }
}
