<?php

namespace App\Http\Controllers;

use App\Services\ContentLanguages;
use App\Services\CourseAccess;
use App\Services\CourseLanguage;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Автоперевод слова / фразы для словаря: транскрипция и переводы на языки
 * перевода курса (по умолчанию казахский и русский). Исходный язык —
 * изучаемый язык курса (course_id), без курса — английский.
 * Ответ: {transcription, kk, ru, uz, …} — ключи по тегам языков
 */
class TranslateController extends Controller
{
    public function translate(Request $request)
    {
        $text = $request->input('text');
        $courseId = null;
        $language = $this->sourceLanguage($request, $courseId);
        $from = $language['en'];
        $withTranscription = $request->transcription === 'true' || $request->transcription === true;

        // Языки перевода: из запроса (langs=kk,ru) или языки курса; исходный язык не переводим
        $tags = array_values(array_intersect(
            array_filter(explode(',', (string) $request->input('langs', ''))) ?: ContentLanguages::tagsForCourse($courseId),
            array_keys(ContentLanguages::AI_NAMES)
        ));

        // Запросы параллельно — на 4–5 языков ответ не дольше, чем на один
        $responses = Http::pool(function (Pool $pool) use ($tags, $from, $text, $language, $withTranscription) {
            $requests = [];
            if ($withTranscription) {
                $requests[] = $this->ask($pool->as('transcription'),
                    "Make a {$language['transcription']} of this {$from} text, formatted like [text]. "
                    . 'Do not add any extra text before or after the transcription.',
                    $text
                );
            }
            foreach ($tags as $tag) {
                $to = ContentLanguages::aiName($tag);
                $requests[] = $this->ask($pool->as($tag),
                    "You are a translator from {$from} to {$to}. Translate what I write. "
                    . "Display only the {$to} translation and nothing else. Give ONE most common translation for a language learner dictionary: no alternatives, explanations, quotes or final full stop; start with a lowercase letter unless it is a proper name or a whole sentence.",
                    $text
                );
            }

            return $requests;
        });

        foreach ($responses as $response) {
            \App\Services\AiUsage::openaiChat($response, 'gpt-6-astra', 'translate');
        }

        $content = function ($key) use ($responses) {
            $response = $responses[$key] ?? null;

            return $response instanceof \Illuminate\Http\Client\Response
                ? trim((string) ($response->json('choices.0.message.content') ?? ''))
                : '';
        };

        $out = ['transcription' => $withTranscription ? $content('transcription') : ''];
        foreach ($tags as $tag) {
            $out[$tag] = $content($tag);
        }

        return response()->json($out);
    }

    /** Язык курса, если пользователь его видит; иначе — английский. $courseId — найденный курс */
    protected function sourceLanguage(Request $request, ?int &$courseId): array
    {
        $languages = app(CourseLanguage::class);
        if ($request->filled('course_id')) {
            $access = app(CourseAccess::class);
            $course = $access->findCourse($request->course_id);
            if ($access->canView(auth()->user(), $course, true)) {
                $courseId = (int) $course->course_id;
                return $languages->forCourse($course->course_id);
            }
        }
        return $languages->get(CourseLanguage::DEFAULT);
    }

    protected function ask($request, string $system, $text)
    {
        return $request->withToken(config('services.openai.key'))->post(config('services.openai.url') . '/chat/completions', [
            'model' => 'gpt-6-astra',
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $text],
            ],
        ]);
    }
}
