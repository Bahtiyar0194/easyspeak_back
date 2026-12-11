<?php

/**
 * Цены ИИ для учёта расходов (App\Services\AiUsage) и лимиты.
 *
 * Цены в долларах, примерные — сверяйте с прайсами OpenAI, ElevenLabs и Google
 * и правьте здесь (после правки на сервере: php artisan config:cache).
 * Модель, которой нет в списке, записывается с нулевой стоимостью.
 */
return [

    // За 1 млн токенов: input — запрос, output — ответ
    'tokens' => [
        'gpt-4o' => ['input' => 2.50, 'output' => 10.00],
        'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
        'gpt-4.1' => ['input' => 2.00, 'output' => 8.00],
        'gpt-4.1-mini' => ['input' => 0.40, 'output' => 1.60],
        'gpt-5' => ['input' => 1.25, 'output' => 10.00],
        'gpt-5-mini' => ['input' => 0.25, 'output' => 2.00],
        'gpt-5.4' => ['input' => 1.25, 'output' => 10.00],
        // Распознавание речи: input — аудио, output — текст
        'gpt-4o-transcribe' => ['input' => 6.00, 'output' => 10.00],
        'gpt-4o-mini-transcribe' => ['input' => 3.00, 'output' => 5.00],
        // Картинки: input — текст запроса, output — картинка
        'gpt-image-1' => ['input' => 5.00, 'output' => 40.00],
        'gpt-image-2' => ['input' => 5.00, 'output' => 40.00],
        'gemini-3-flash-preview' => ['input' => 0.50, 'output' => 3.00],
    ],

    // За 1000 символов озвучки
    'characters' => [
        'gpt-4o-mini-tts' => 0.015,
        'tts-1' => 0.015,
        // ElevenLabs: цена символа зависит от вашего тарифа ElevenLabs
        'eleven_v3' => 0.22,
        'eleven_multilingual_v2' => 0.22,
        'eleven_flash_v2_5' => 0.11,
    ],

    // Картинка, если сервис не вернул токены
    'image' => [
        'gpt-image-1' => 0.011,
        'gpt-image-2' => 0.011,
    ],

    // Запросов ИИ в мастере уроков (план, «Другой вариант», подсказки тем)
    // на школу в сутки — защита от злоупотреблений; создание урока — по тарифу
    'daily_lesson_requests' => (int) env('AI_DAILY_LESSON_REQUESTS', 100),
];
