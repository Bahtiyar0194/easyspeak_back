<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use GuzzleHttp\Client;

class TextToSpeechService
{
    /**
     * Голос учителя языка (OpenAI gpt-4o-mini-tts, поле instructions).
     * Раньше стоял пример OpenAI для службы поддержки — с извинениями
     */
    const TEACHER_VOICE = "Voice: a friendly, patient language teacher.\n\n"
        . "Tone: warm, encouraging and calm; never sounds bored or hurried.\n\n"
        . "Pacing: slightly slower than normal conversation so a learner can follow; clear articulation of every word.\n\n"
        . "Pronunciation: native and natural for each language in the text; example words and phrases are pronounced especially clearly.\n\n"
        . "Pauses: short pauses between sentences and before example phrases.";

    /**
     * Текст для голоса: без HTML, markdown и эмодзи (их озвучка звучит странно).
     * Ответы ИИ хранятся как HTML (Str::markdown)
     */
    public function speakableText(?string $text): string
    {
        // Границы абзацев, заголовков и пунктов — переносы строк (паузы в голосе)
        $text = preg_replace('/<\/(p|h[1-6]|li|div|tr)>|<br\s*\/?>/iu', "\n", (string) $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Markdown, который мог остаться: заголовки, жирный / курсив, маркеры списков, код
        $text = preg_replace('/^\s{0,3}#{1,6}\s*/mu', '', $text);
        $text = preg_replace('/(\*\*|__|\*|`+)/u', '', $text);
        $text = preg_replace('/^\s*[-•]\s+/mu', '', $text);
        // Эмодзи и пиктограммы
        $text = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}]/u', '', $text);
        return trim(preg_replace('/[ \t]+/u', ' ', $text));
    }

    /**
     * $language — код изучаемого языка (ISO 639-1) или null: ElevenLabs получает
     * language_code, OpenAI — указание в instructions
     */
    public function textToSpeech($service, $text, $voice_id, $model, $language = null){

        switch ($service) {
            case 'openai':

                $apiKey = config('services.openai.key');
                $apiUrl = config('services.openai.url');
                
                $instructions = self::TEACHER_VOICE;

                if ($language) {
                    $instructions = 'Speak in ' . config("course_languages.$language.en", 'English')
                        . " with native pronunciation.\n\n" . $instructions;
                }

                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                ])->post($apiUrl . '/audio/speech', [
                    'model' => $model ?? 'gpt-4o-mini-tts',
                    'input' => $text,
                    'voice' => $voice_id,
                    'instructions' => $instructions
                ]);

                if ($response->successful()) {
                    AiUsage::characters('openai', $model ?? 'gpt-4o-mini-tts', (string) $text);
                }
                break;

            case 'elevenlabs':

                $apiKey = config('services.elevenlabs.key');
                $apiUrl = config('services.elevenlabs.url');

                $payload = [
                    'text' => $text,
                    'model_id' => $model, //eleven_multilingual_v2
                    'voice_settings' => [
                        'stability' => 0.5,
                        'similarity_boost' => 0.75,
                    ],
                ];

                $send = function ($payload) use ($apiKey, $apiUrl, $voice_id) {
                    return Http::withHeaders([
                        'xi-api-key' => $apiKey,
                        'Content-Type' => 'application/json',
                    ])->post("{$apiUrl}/v1/text-to-speech/{$voice_id}", $payload);
                };

                if ($language) {
                    // Не каждая модель принимает language_code — тогда без подсказки
                    $response = $send($payload + ['language_code' => $language]);
                    if ($response->status() === 400 || $response->status() === 422) {
                        $response = $send($payload);
                    }
                } else {
                    $response = $send($payload);
                }
                if ($response->successful()) {
                    AiUsage::characters('elevenlabs', $model, (string) $text);
                }
                break;
            default:
                # code...
                break;
        }

        return $response;
    }

    /** $language — изучаемый язык: текст смешанный, каждую часть читать с родным произношением */
    public function textToSpeechStream($service, $text, $voice_id, $model, $language = null){

        $client = new Client();

        switch ($service) {
            case 'openai':

                $apiKey = config('services.openai.key');
                $apiUrl = config('services.openai.url');
                
                $instructions = self::TEACHER_VOICE;

                if ($language && $language !== 'en') {
                    $instructions = 'The text mixes ' . config("course_languages.$language.en", 'English')
                        . ' with Russian or Kazakh. Pronounce every part with native pronunciation of its own language.'
                        . "\n\n" . $instructions;
                }

                $response = $client->request('POST', $apiUrl . '/audio/speech', [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $apiKey,
                        'Content-Type' => 'application/json',
                    ],
                    'json' => [
                        'model' => $model ?? 'gpt-4o-mini-tts',
                        'input' => $text,
                        'voice' => $voice_id,
                        'instructions' => $instructions,
                        'response_format' => 'wav',
                    ],
                    'stream' => true,
                ]);

                AiUsage::characters('openai', $model ?? 'gpt-4o-mini-tts', (string) $text);
                break;

            case 'elevenlabs':

                $apiKey = config('services.elevenlabs.key');
                $apiUrl = config('services.elevenlabs.url');

                $response = $client->request('POST', "{$apiUrl}/v1/text-to-speech/{$voice_id}/stream?output_format=mp3_44100_128", [
                    'headers' => [
                        'xi-api-key' => $apiKey,
                        'Content-Type' => 'application/json',
                    ],
                    'json' => [
                        'text' => $text,
                        'model_id' => $model, // например eleven_multilingual_v2
                        'voice_settings' => [
                            'stability' => 0.5,
                            'similarity_boost' => 0.75,
                        ],
                    ],
                    'stream' => true,
                ]);

                AiUsage::characters('elevenlabs', $model, (string) $text);

                break;
            default:
                # code...
                break;
        }

        return $response;
    }
}
?>