<?php

namespace App\Http\Controllers;

use App\Models\AiExplain;
use App\Models\SpeakingExplain;
use App\Models\MediaFile;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Storage;
use LanguageDetection\Language;

use App\Services\TextToSpeechService;


class SpeakingController extends Controller
{
    protected $textToSpeechService;

    protected $speechDrivers;

    public function __construct(Request $request, TextToSpeechService $textToSpeechService)
    {
        $this->textToSpeechService = $textToSpeechService;

        $this->speechDrivers = [
            [
                'name' => 'openai',
                'voice_id' => 'nova', //coral
                'model' => 'gpt-4o-mini-tts', //gpt-audio
            ],
            [
                'name' => 'elevenlabs',
                'voice_id' => '56AoDkrOh6qfVPDXZ7Pt', //Cassidy
                'model' => 'eleven_v3' //eleven_flash_v2_5
            ]
        ];
    }

    /**
     * Языки для переключателя Speaky: изучаемые языки курсов, которые видит
     * ученик. По умолчанию — язык курса, который он проходил последним
     */
    public function languages(Request $request)
    {
        $codes = $this->learnerLanguageCodes();
        $lang = app()->getLocale();

        return response()->json([
            'languages' => collect($codes)->map(fn ($code) => [
                'code' => $code,
                'name' => config("course_languages.$code.$lang", config("course_languages.$code.ru", $code)),
            ])->values(),
            'default' => $this->defaultLanguageCode($codes),
        ], 200);
    }

    /** Коды изучаемых языков из курсов, видимых пользователю (без курсов — английский) */
    protected function learnerLanguageCodes(): array
    {
        $codes = DB::table('courses')
            ->where(fn ($q) => app(\App\Services\CourseAccess::class)->scopeVisible($q, auth()->user()))
            ->where('courses.show_status_id', 1)
            ->orderBy('courses.course_id')
            ->pluck('courses.target_lang')
            ->filter(fn ($code) => config("course_languages.$code"))
            ->unique()
            ->values()
            ->all();

        return $codes ?: [\App\Services\CourseLanguage::DEFAULT];
    }

    /** Язык курса, по которому ученик занимался последним (если он среди доступных) */
    protected function defaultLanguageCode(array $codes): string
    {
        $last = DB::table('lesson_progress')
            ->join('lessons', 'lessons.lesson_id', '=', 'lesson_progress.lesson_id')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->join('courses', 'courses.course_id', '=', 'course_levels.course_id')
            ->where('lesson_progress.learner_id', auth()->user()->user_id)
            ->orderByDesc('lesson_progress.updated_at')
            ->value('courses.target_lang');

        return in_array($last, $codes, true) ? $last : $codes[0];
    }

    /** Язык из запроса, если он есть среди языков ученика, иначе язык по умолчанию */
    protected function requestLanguage(Request $request): string
    {
        $codes = $this->learnerLanguageCodes();
        return in_array($request->input('target_lang'), $codes, true)
            ? $request->input('target_lang')
            : $this->defaultLanguageCode($codes);
    }

    /**
     * Убрать из ответа строку «[[PROFILE]] {...}» и сохранить узнанное
     * (имя, уровень, интересы). Пустые значения прежнее не затирают
     */
    protected function takeProfileLine(string $answer, $userId, string $targetLang): string
    {
        if (!preg_match('/\[\[PROFILE\]\]\s*(\{.*?\})\s*$/su', $answer, $m)) {
            // Модель могла написать метку без JSON — всё равно не показываем её
            return trim(preg_replace('/\[\[PROFILE\]\].*$/su', '', $answer));
        }

        $answer = trim(substr($answer, 0, strpos($answer, $m[0])) ?: '');
        $data = json_decode($m[1], true);

        if (is_array($data)) {
            $clean = function ($value, $max) {
                if (is_array($value)) {
                    $value = implode(', ', array_filter($value, 'is_string'));
                }
                $value = is_string($value) ? trim(strip_tags($value)) : '';
                return ($value === '' || strtolower($value) === 'null') ? null : mb_substr($value, 0, $max);
            };

            $fields = array_filter([
                'name' => $clean($data['name'] ?? null, 100),
                'level' => $clean($data['level'] ?? null, 50),
                'interests' => $clean($data['interests'] ?? null, 500),
            ]);

            if ($fields) {
                DB::table('speaking_profiles')->updateOrInsert(
                    ['user_id' => $userId, 'target_lang' => $targetLang],
                    $fields + ['updated_at' => now(), 'created_at' => now()]
                );
            }
        }

        return $answer;
    }

    public function get_chat(Request $request){
        $auth_user_id = auth()->user()->user_id;
        $target_lang = $this->requestLanguage($request);

        $chat = SpeakingExplain::leftJoin('ai_explains', 'speaking_explains_chat.explain_id', '=', 'ai_explains.explain_id')
        ->leftJoin('files', 'ai_explains.audio_file_id', '=', 'files.file_id')
        ->where('speaking_explains_chat.user_id', $auth_user_id)
        ->where('speaking_explains_chat.target_lang', $target_lang)
        ->select(
            'speaking_explains_chat.uuid',
            'speaking_explains_chat.like',
            'speaking_explains_chat.user_prompt',
            'speaking_explains_chat.created_at',
            'ai_explains.content as ai_content',
            'files.target'
        );

        // Последние 20, более ранние — по ?before={uuid}
        return response()->json(
            app(\App\Services\ChatHistory::class)->page($chat, 'speaking_explains_chat', $request),
            200
        );
    }


    public function explain(Request $request){
        $text_driver = 'openai'; // 'openai' или 'gemini'
        $auth_user_id = auth()->user()->user_id;
        $user_prompt = $request->prompt;
        $target_lang = $this->requestLanguage($request);

        $speech_driver = $this->speechDrivers[0];

            // Берём последние 10 сообщений (разговор на этом языке)
            $oldMessages = SpeakingExplain::leftJoin('ai_explains', 'speaking_explains_chat.explain_id', '=', 'ai_explains.explain_id')
            ->where('speaking_explains_chat.user_id', $auth_user_id)
            ->where('speaking_explains_chat.target_lang', $target_lang)
            ->select(
                'speaking_explains_chat.user_prompt', // prompt пользователя 
                'ai_explains.content as ai_content' // ответ от ии
            )
            ->orderBy('speaking_explains_chat.id', 'desc')
            ->take(10)
            ->get()
            ->reverse()
            ->values();

            // Промпт — общий шаблон для всех языков (App\Services\SpeakingPrompt):
            // изучаемый язык из курса, объяснения — на языке интерфейса ученика
            $interfaceLang = \App\Models\Language::where('lang_id', auth()->user()->lang_id)->value('lang_tag');
            $systemPrompt = app(\App\Services\SpeakingPrompt::class)->build($target_lang, $interfaceLang);

            // Что Speaky уже знает об ученике — не переспрашивает
            $profile = DB::table('speaking_profiles')
                ->where('user_id', $auth_user_id)
                ->where('target_lang', $target_lang)
                ->first();

            $known = array_filter([
                'name' => $profile->name ?? null,
                'level' => $profile->level ?? null,
                'interests' => $profile->interests ?? null,
            ]);

            $systemPrompt .= "\n# Student Profile (remembered from earlier conversations)\n"
                . ($known
                    ? json_encode($known, JSON_UNESCAPED_UNICODE) . "\nUse this; do not ask again for what is already known.\n"
                    : "Nothing is known yet.\n")
                . "\n# Profile Line (required)\n"
                . "At the very end of EVERY reply add one separate line exactly like this:\n"
                . "[[PROFILE]] {\"name\": \"...\", \"level\": \"...\", \"interests\": \"...\"}\n"
                . "Use null for anything still unknown. This line is hidden from the student, so never mention it.";

            if ($text_driver === 'gemini') {
                // Форматируем историю под Gemini (раньше история терялась:
                // массив собирался в локальную переменную внутри map)
                $contents = [];
                foreach ($oldMessages as $m) {
                    $contents[] = [
                        'role' => 'user',
                        'parts' => [['text' => $m->user_prompt]]
                    ];
                    $contents[] = [
                        'role' => 'model',
                        'parts' => [['text' => $m->ai_content]]
                    ];
                }

                // Добавляем текущий вопрос
                $contents[] = [
                    'role' => 'user',
                    'parts' => [['text' => $user_prompt]]
                ];

                $response = Http::timeout(30)
                ->retry(2, 200)
                ->post(config('services.gemini.url')."/v1beta/models/gemini-3-flash-preview:generateContent?key=" . config('services.gemini.key'), [
                    'system_instruction' => [
                        'parts' => [['text' => $systemPrompt]]
                    ],
                    'contents' => $contents,
                    'generationConfig' => [
                        'temperature' => 0.7,
                    ]
                ]);

                \App\Services\AiUsage::gemini($response, 'gemini-3-flash-preview', 'speaky');
                $answer = $response->json()['candidates'][0]['content']['parts'][0]['text'] ?? null;
            } 
            else {
                // Логика OpenAI
                $messages = [
                    ['role' => 'system', 'content' => $systemPrompt]
                ];

                foreach ($oldMessages as $m) {
                    $messages[] = [
                        'role' => 'user',
                        'content' => $m->user_prompt
                    ];
                    $messages[] = [
                        'role' => 'assistant',
                        'content' => $m->ai_content
                    ];
                }

                $messages[] = [
                    'role' => 'user',
                    'content' => $user_prompt
                ];

                $response = Http::withToken(config('services.openai.key'))
                    ->timeout(30)
                    ->retry(2, 200)
                    ->post(config('services.openai.url') . '/chat/completions', [
                        'model' => 'gpt-4o', // gpt-5.2 еще не вышла в 2026, вероятно вы имели в виду актуальную версию
                        'messages' => $messages
                    ]);

                \App\Services\AiUsage::openaiChat($response, 'gpt-4o', 'speaky');
                $answer = $response->json()['choices'][0]['message']['content'] ?? null;
            }

            // Строка профиля: убрать из ответа, узнанное — запомнить
            if ($answer) {
                $answer = $this->takeProfileLine($answer, $auth_user_id, $target_lang);
            }

            if ($answer) {
                $new_explain = new AiExplain();
                $new_explain->content = Str::markdown($answer);
                $new_explain->text_driver = $text_driver;
                $new_explain->save();

                $new_dialog = new SpeakingExplain();
                $new_dialog->uuid = str_replace('-', '', (string) Str::uuid());
                $new_dialog->user_prompt = $user_prompt;
                $new_dialog->user_id = $auth_user_id;
                $new_dialog->target_lang = $target_lang;
                $new_dialog->explain_id = $new_explain->explain_id;
                $new_dialog->save();

                return response()->json([
                    'uuid' => $new_dialog->uuid,
                    'text' => $new_explain->content,
                ], 200);
            }

            return response()->json(['error' => 'API Error', 'message' => $response->json()], 400);
    }

    public function audio_explain(Request $request){
        $speech_driver = $this->speechDrivers[0];

        $speaking_explain = SpeakingExplain::where('uuid', $request->uuid)
        ->firstOrFail();

        $ai_explain = AiExplain::findOrFail($speaking_explain->explain_id);

        if ($ai_explain->audio_file_id) {
            $file = MediaFile::findOrFail($ai_explain->audio_file_id);

            return response()->file(storage_path('app/public/' . $file->target));
        }
        else{
            
            // Ответ Speaky смешивает изучаемый язык и русский / казахский — каждую часть с родным произношением
            $streamResponse = \App\Services\AiUsage::during('speaky_audio', fn () => $this->textToSpeechService->textToSpeechStream(
                $speech_driver['name'],
                // Голосу — чистый текст: без HTML-разметки и эмодзи
                $this->textToSpeechService->speakableText($ai_explain->content),
                $speech_driver['voice_id'],
                $speech_driver['model'],
                $speaking_explain->target_lang ?? null
            ));

            $file_name = uniqid() . '.mp3';
            $file_path = storage_path("app/public/{$file_name}");

            // перед стримом
            ignore_user_abort(true); //Если пользователь покинул страницу
            set_time_limit(0);

            return response()->stream(function () use ($streamResponse, $file_name, $file_path, $ai_explain, $speech_driver) {
                if (ob_get_level()) ob_end_clean();

                $body = $streamResponse->getBody();
                $file = fopen($file_path, 'wb');

                try {
                    while (!$body->eof()) {
                        $chunk = $body->read(4096);

                        if (!$chunk) continue;

                        echo $chunk;
                        flush();

                        fwrite($file, $chunk);
                    }

                } catch (\Throwable $e) {

                    fclose($file);
                    @unlink($file_path); // ❌ удаляем битый файл

                    throw $e;

                } finally {

                    if (is_resource($file)) {
                        fclose($file);
                    }
                }

                // 👉 сохраняем файл в БД ПОСЛЕ завершения стрима 
                // 👉 выполняется только если не было ошибок

                $file_size = filesize($file_path);

                $new_file = new MediaFile();
                $new_file->file_name = $file_name;
                $new_file->target = basename($file_path);
                $new_file->size = $file_size / 1048576;
                $new_file->material_type_id = 2;
                $new_file->show_on_library = 0;
                $new_file->save();

                $ai_explain->audio_file_id = $new_file->file_id;
                $ai_explain->audio_driver = $speech_driver['name'];
                $ai_explain->save();

            }, 200, [
                'Content-Type' => 'audio/mpeg',
                'Cache-Control' => 'no-cache, no-store, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => '0',
                'Connection' => 'keep-alive', // Важно для стабильного потока
                'X-Accel-Buffering' => 'no', // 🔥 важно для nginx
            ]);
        }
    }

    public function feedback(Request $request){
        $auth_user_id = auth()->user()->user_id;
        $feedback = $request->feedback;

        $speaking_explain = SpeakingExplain::where('uuid', $request->uuid)
        ->where('user_id', $auth_user_id)
        ->firstOrFail();

        $speaking_explain->like = isset($feedback) ? $feedback : null;
        $speaking_explain->save();

        return response()->json('success', 200);
    }

    /**
     * «Начать заново»: удалить свою историю разговора на этом языке.
     * Что Speaky знает об ученике (имя, уровень, интересы) — остаётся
     */
    public function clear_chat(Request $request)
    {
        $removed = SpeakingExplain::where('user_id', auth()->user()->user_id)
            ->where('target_lang', $this->requestLanguage($request))
            ->delete();

        return response()->json(['deleted' => $removed], 200);
    }
}
