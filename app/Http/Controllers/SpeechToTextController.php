<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class SpeechToTextController extends Controller
{
    public function stt(Request $request)
    {
        $request->validate([
            'audio' => 'required|file',
        ]);

        $file = $request->file('audio');

        // Подсказка модели: ученик говорит на изучаемом языке или на родном.
        // Один язык не задаём — вопрос учителю ИИ часто задают по-русски
        $params = ['model' => 'gpt-4o-transcribe'];
        $target = config('course_languages.' . $request->input('target_lang') . '.en');
        if ($target) {
            $params['prompt'] = "The speaker is a language learner. They may speak {$target}, Russian or Kazakh, "
                . 'sometimes mixing them. Transcribe exactly what is said, in the original language and script.';
        }

        $response = Http::withToken(config('services.openai.key'))
            ->timeout(30)
            ->retry(2, 200)
            ->attach(
                'file',
                fopen($file->getPathname(), 'r'),
                $file->getClientOriginalName()
            )
            ->post(config('services.openai.url') . '/audio/transcriptions', $params);

        \App\Services\AiUsage::openaiChat($response, $params['model'], 'speech_to_text');

        if ($response->failed()) {
            return response()->json([
                'error' => $response->json(),
            ], 400);
        }

        return response()->json([
            'text' => $response->json('text'),
        ], 200);
    }
}
