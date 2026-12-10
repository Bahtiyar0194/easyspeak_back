<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],


    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
    ],

    'greenapi' => [
        'instance_id' => env('GREEN_API_INSTANCE_ID'),
        'api_token' => env('GREEN_API_TOKEN'),
        'api_url' => env('GREEN_API_URL')
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'url' => env('OPENAI_API_URL'),
        // Модель для проверки ответов в задании «Ответь на вопросы»
        'answer_check_model' => env('OPENAI_ANSWER_CHECK_MODEL', 'gpt-4o'),
        // Перевод содержимого курса на новый язык курса (CourseTranslationService)
        'translate_model' => env('OPENAI_TRANSLATE_MODEL', 'gpt-4o'),
        // Картинки к словам (WordImageService)
        'image_model' => env('OPENAI_IMAGE_MODEL', 'gpt-image-2'),
        'image_quality' => env('OPENAI_IMAGE_QUALITY', 'low'),
    ],

    // Код читает настройки через config(), а не env(): после
    // `php artisan config:cache` env() вне файлов config возвращает null

    'elevenlabs' => [
        'key' => env('ELEVENLABS_API_KEY'),
        'url' => env('ELEVENLABS_API_URL'),
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'url' => env('GEMINI_API_URL'),
    ],

    'tiptoppay' => [
        'public_id' => env('TIPTOPPAY_PUBLIC_ID'),
        'secret_key' => env('TIPTOPPAY_SECRET_KEY'),
        'api_url' => env('TIPTOPPAY_API_URL'),
        'api_post_3ds_url' => env('TIPTOPPAY_API_POST_3DS_URL'),
        'checkout_url' => env('TIPTOPPAY_CHECKOUT_URL'),
        'public_id_marketplace' => env('TIPTOPPAY_PUBLIC_ID_MARKETPLACE'),
        'secret_key_marketplace' => env('TIPTOPPAY_SECRET_KEY_MARKETPLACE'),
        'submerchant_public_id' => env('TIPTOPPAY_SUBMERCHANT_PUBLIC_ID'),
    ],

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'whatsapp_number' => env('TWILIO_WHATSAPP_NUMBER'),
    ],

    // Видео: превью и обработка (ProcessVideoJob, VideoThumbnailService)
    'ffmpeg' => [
        'ffmpeg' => env('FFMPEG_PATH', '/usr/bin/ffmpeg'),
        'ffprobe' => env('FFPROBE_PATH', '/usr/bin/ffprobe'),
    ],
];
