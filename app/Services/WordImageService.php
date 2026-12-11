<?php

namespace App\Services;

use App\Models\MediaFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Image;

/**
 * Картинка к слову, нарисованная ИИ (OpenAI Images).
 * Единый стиль: простая иллюстрация на светлом фоне, без букв и надписей —
 * иначе картинка подсказывает ответ. Размер — как при ручной загрузке (500px).
 * Модель — OPENAI_IMAGE_MODEL (по умолчанию gpt-image-2)
 */
class WordImageService
{
    const WIDTH = 500;

    /**
     * Нарисовать слово. $meaning — перевод (уточняет смысл многозначных слов),
     * $audience — для кого (дети / взрослые). Возвращает JPEG 500px
     */
    public function generate(string $word, string $languageEn, ?string $meaning = null, ?string $audience = null): string
    {
        $meaningText = $meaning ? " (meaning: \"{$meaning}\")" : '';
        $audienceText = $audience ? " for {$audience}" : '';
        $prompt = "A simple, friendly flat illustration that clearly shows the meaning of the {$languageEn} word \"{$word}\"{$meaningText}, "
            . "for a language-learning flashcard{$audienceText}. One clear subject, centered, plain light background, soft colours. "
            . "Absolutely no text, no letters, no numbers, no captions, no watermarks.";

        $response = Http::withToken(config('services.openai.key'))
            ->timeout(120)
            ->retry(2, 1500, fn ($e) => !($e instanceof \Illuminate\Http\Client\RequestException) || $e->response->serverError())
            ->post(rtrim(config('services.openai.url'), '/') . '/images/generations', [
                'model' => config('services.openai.image_model'),
                'prompt' => $prompt,
                'size' => '1024x1024',
                'quality' => config('services.openai.image_quality'),
                'n' => 1,
            ]);

        AiUsage::openaiImage($response, (string) config('services.openai.image_model'), 'word_image');

        $base64 = $response->ok() ? $response->json('data.0.b64_json') : null;
        if (!$base64) {
            throw new \RuntimeException('Image generation failed: ' . $response->status() . ' ' . mb_substr($response->body(), 0, 300));
        }

        return (string) Image::make(base64_decode($base64))
            ->resize(self::WIDTH, null, fn ($c) => $c->aspectRatio())
            ->encode('jpg', 85);
    }

    /** Сохранить картинку как файл медиатеки (как при ручной загрузке). Возвращает file_id */
    public function store(string $binary, string $name): int
    {
        $fileName = uniqid('img_') . '.jpg';
        Storage::disk('local')->put('/public/' . $fileName, $binary);

        $file = new MediaFile();
        $file->file_name = mb_substr($name, 0, 190);
        $file->target = $fileName;
        $file->size = strlen($binary) / 1048576;
        $file->material_type_id = 3;
        $file->save();

        return $file->file_id;
    }

    /** Картинка из формы слова (режим «Сгенерировать»): base64 → файл. null — картинки нет */
    public function storeBase64(?string $base64, string $name): ?int
    {
        $binary = $base64 ? base64_decode($base64, true) : false;
        if (!$binary) {
            return null;
        }
        // Пересжимаем: в поле могли подложить что угодно — сохраняем только картинку
        $binary = (string) Image::make($binary)
            ->resize(self::WIDTH, null, fn ($c) => $c->aspectRatio())
            ->encode('jpg', 85);

        return $this->store($binary, $name);
    }
}
