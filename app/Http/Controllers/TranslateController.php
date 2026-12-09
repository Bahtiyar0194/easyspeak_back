<?php

namespace App\Http\Controllers;

use App\Services\CourseAccess;
use App\Services\CourseLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Автоперевод слова / фразы для словаря: транскрипция и переводы на русский
 * и казахский. Исходный язык — изучаемый язык курса (course_id), без курса —
 * английский
 */
class TranslateController extends Controller
{
    public function translate(Request $request)
    {
        $text = $request->input('text');
        $language = $this->sourceLanguage($request);
        $from = $language['en'];

        if ($request->transcription === 'true' || $request->transcription === true) {
            $responseTranscription = $this->ask(
                "Make a {$language['transcription']} of this {$from} text, formatted like [text]. "
                . 'Do not add any extra text before or after the transcription.',
                $text
            );
        }

        $responseRu = $this->ask(
            "You are a translator from {$from} to Russian. Translate what I write. "
            . 'Display only the Russian translation in Cyrillic and nothing else. Give ONE most common translation for a language learner dictionary: no alternatives, explanations, quotes or final full stop; start with a lowercase letter unless it is a proper name or a whole sentence.',
            $text
        );

        $responseKk = $this->ask(
            "You are a translator from {$from} to Kazakh. Translate what I write. "
            . 'Display only the Kazakh translation in Cyrillic and nothing else. Give ONE most common translation for a language learner dictionary: no alternatives, explanations, quotes or final full stop; start with a lowercase letter unless it is a proper name or a whole sentence.',
            $text
        );

        return response()->json([
            'transcription' => isset($responseTranscription) ? ($responseTranscription['choices'][0]['message']['content'] ?? '') : '',
            'ru' => $responseRu['choices'][0]['message']['content'] ?? '',
            'kk' => $responseKk['choices'][0]['message']['content'] ?? '',
        ]);
    }

    /** Язык курса, если пользователь его видит; иначе — английский */
    protected function sourceLanguage(Request $request): array
    {
        $languages = app(CourseLanguage::class);
        if ($request->filled('course_id')) {
            $access = app(CourseAccess::class);
            $course = $access->findCourse($request->course_id);
            if ($access->canView(auth()->user(), $course, true)) {
                return $languages->forCourse($course->course_id);
            }
        }
        return $languages->get(CourseLanguage::DEFAULT);
    }

    protected function ask(string $system, $text)
    {
        return Http::withToken(config('services.openai.key'))->post(config('services.openai.url') . '/chat/completions', [
            'model' => 'gpt-6-astra',
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $text],
            ],
        ]);
    }
}
