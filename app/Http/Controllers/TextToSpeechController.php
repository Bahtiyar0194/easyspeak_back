<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use App\Services\TextToSpeechService;

class TextToSpeechController extends Controller
{
    protected $textToSpeechService;

    public function __construct(Request $request, TextToSpeechService $textToSpeechService)
    {
        $this->textToSpeechService = $textToSpeechService;
    }

    /**
     * Голоса ElevenLabs, сгруппированные по языку курса (?lang=kk):
     * native — родной язык голоса, speaks — голос проверен на этом языке,
     * other — остальные (озвучат с акцентом). Без lang все голоса в other.
     * Ответ ElevenLabs кэшируется на час
     */
    public function list_voices(Request $request)
    {
        $apiKey = config('services.elevenlabs.key');
        $apiUrl = config('services.elevenlabs.url');

        $voices = \Cache::get('elevenlabs_voices');

        if ($voices === null) {
            $response = Http::withHeaders([
                'xi-api-key' => $apiKey,
            ])->get($apiUrl.'/v1/voices');

            if (!$response->ok()) {
                return response()->json([
                    'error' => 'Не удалось получить список голосов',
                    'message' => $response->body(),
                ], 400);
            }

            $voices = $response->json('voices') ?? [];
            \Cache::put('elevenlabs_voices', $voices, now()->addHour());
        }

        $lang = strtolower(substr((string) $request->input('lang', ''), 0, 2));
        $order = ['native' => 0, 'speaks' => 1, 'other' => 2];

        $list = collect($voices)->map(function ($v) use ($lang) {
            $native = strtolower((string) ($v['labels']['language'] ?? ''));
            $verified = collect($v['verified_languages'] ?? [])
                ->pluck('language')->map(fn ($l) => strtolower((string) $l));

            $group = 'other';
            if ($lang !== '' && $native === $lang) {
                $group = 'native';
            } elseif ($lang !== '' && $verified->contains($lang)) {
                $group = 'speaks';
            }

            return [
                'voice_id' => $v['voice_id'],
                'name' => $v['name'],
                'group' => $group,
                'preview_url' => $v['preview_url'] ?? null,
            ];
        })
            ->sortBy(fn ($v) => sprintf('%d %s', $order[$v['group']], mb_strtolower($v['name'])))
            ->values();

        return response()->json(['voices' => $list], 200);
    }

    public function list_models()
    {
        $apiKey = config('services.elevenlabs.key');
        $apiUrl = config('services.elevenlabs.url');

        $response = Http::withHeaders([
            'xi-api-key' => $apiKey,
        ])->get($apiUrl.'/v1/models');

        if ($response->ok()) {
            return response()->json($response->json(), 200);
        }

        return response()->json([
            'error' => 'Не удалось получить список моделей',
            'message' => $response->body(),
        ], 400);
    }

    public function tts(Request $request)
    {
        $text = $request->input('text');
        $voice_id = $request->input('voice_id');

        $service = 'elevenlabs';
        $model = "eleven_v3"; //$model = $request->input('model', 'tts-1'); //от openai

        if (!$text) {
            return response()->json('Поле "text" обязательно.', 422);
        }

        if (!$voice_id) {
            return response()->json(trans('auth.choose_a_voice'), 422);
        }

        // Изучаемый язык (код ISO 639-1): короткие слова не читаются с чужим акцентом
        $language = config('course_languages.' . $request->input('lang')) ? $request->input('lang') : null;

        $response = $this->textToSpeechService->textToSpeech($service, $text, $voice_id, $model, $language);

        if ($response->ok()) {
            return response()->json([
                'base64' => base64_encode($response->body()),
            ], 200);
        }

        return response()->json(['error' => $response->json()], 400);
    }
}
?>