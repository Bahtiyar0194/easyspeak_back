<?php

namespace App\Services;

use App\Models\Block;
use App\Models\Dictionary;
use App\Models\DictionaryTranslate;
use App\Models\Lesson;
use App\Models\LessonDictionary;
use App\Models\LessonDictionaryCategory;
use App\Models\LessonDictionaryCategoryLang;
use App\Models\LessonMaterial;
use App\Models\MaterialType;
use App\Models\MediaFile;
use App\Models\Sentence;
use App\Models\SentenceTranslate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Урок, созданный ИИ по брифу методиста.
 *
 * 1. plan()     — ИИ составляет план: название, текст-материал, слова, фразы,
 *                 задания с содержимым. Ничего не сохраняется.
 * 2. normalize()— методист поправил план; проверяем и чистим (тот же код
 *                 проверяет и ответ ИИ).
 * 3. generate() — создаём урок-черновик: материал, слова и фразы (с озвучкой,
 *                 существующие в курсе переиспользуются), словарь урока,
 *                 задания — через обычные обработчики app/Tasks с той же
 *                 проверкой, что и при ручном создании.
 */
class AiLessonService
{
    // Типы заданий, которые ИИ умеет собирать (первый этап: без картинок)
    const TASK_TYPES = [
        'learning_words' => \App\Tasks\LearningWordsTaskHandler::class,
        'form_a_word_out_of_the_letters' => \App\Tasks\FormWordOutOfTheLettersTaskHandler::class,
        'insert_the_missing_letters_in_the_word' => \App\Tasks\MissingLettersTaskHandler::class,
        'form_a_sentence_out_of_the_words' => \App\Tasks\FormSentenceOutOfTheWordsTaskHandler::class,
        'right_or_wrong' => \App\Tasks\RightOrWrongTaskHandler::class,
        'choose_the_right_answer' => \App\Tasks\ChooseTheRightAnswerTaskHandler::class,
    ];

    const CEFR = ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'];
    const AGES = ['6-9', '10-13', '14-17', 'adult'];
    const MINUTES = [15, 30, 45, 60];

    // Объём урока по длительности: слов / фраз / утверждений и вопросов
    const VOLUME = [
        15 => ['words' => 6, 'phrases' => 3, 'items' => 3],
        30 => ['words' => 10, 'phrases' => 5, 'items' => 4],
        45 => ['words' => 12, 'phrases' => 6, 'items' => 5],
        60 => ['words' => 15, 'phrases' => 8, 'items' => 6],
    ];

    // ElevenLabs — как при ручном добавлении слова (fileGenerate.vue)
    const TTS_SERVICE = 'elevenlabs';
    const TTS_MODEL = 'eleven_v3';

    /** Типы заданий, доступные для языка курса */
    public function availableTaskTypes(array $language): array
    {
        $languages = app(CourseLanguage::class);

        return array_values(array_filter(
            array_keys(self::TASK_TYPES),
            fn ($slug) => $languages->taskTypeSupported($slug, $language)
        ));
    }

    // ================= План =================

    /**
     * Слова, которые ученики уже прошли в этом курсе: словари уроков
     * предыдущих уровней и разделов этого уровня до текущего (видимые уроки).
     * ИИ не даёт их как новые, а повторяет в текстах и заданиях
     */
    public function knownWords($sectionId, int $limit = 250): array
    {
        $section = DB::table('course_sections')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->where('course_sections.section_id', $sectionId)
            ->first(['course_sections.sort_num', 'course_levels.level_id', 'course_levels.course_id']);
        if (!$section) {
            return [];
        }

        return DB::table('lesson_dictionary')
            ->join('lesson_dictionary_category', 'lesson_dictionary_category.category_id', '=', 'lesson_dictionary.category_id')
            ->join('lessons', 'lessons.lesson_id', '=', 'lesson_dictionary_category.lesson_id')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->join('dictionary', 'dictionary.word_id', '=', 'lesson_dictionary.word_id')
            ->where('course_levels.course_id', $section->course_id)
            ->where('lessons.is_draft', false)
            ->where('lessons.show_status_id', Lesson::SHOW)
            ->where(function ($q) use ($section) {
                $q->where('course_levels.level_id', '<', $section->level_id)
                    ->orWhere(function ($q) use ($section) {
                        $q->where('course_levels.level_id', $section->level_id)
                            ->where('course_sections.sort_num', '<=', $section->sort_num);
                    });
            })
            // Свежие — первыми: они важнее для повторения
            ->orderByDesc('course_levels.level_id')
            ->orderByDesc('course_sections.sort_num')
            ->orderByDesc('lessons.sort_num')
            ->limit($limit * 2)
            ->pluck('dictionary.word')
            ->map(fn ($w) => trim($w))
            ->unique(fn ($w) => mb_strtolower($w))
            ->take($limit)
            ->values()
            ->all();
    }

    public function plan(array $brief, array $language, array $known = []): array
    {
        $volume = self::VOLUME[$brief['minutes']];
        $types = $brief['task_types'];

        $plan = $this->askJson(
            $this->planPrompt($brief, $language, $volume, $types, $known),
            'Create the lesson plan now. Answer with the JSON object only.'
        );

        [$plan] = $this->normalize($plan, $types);

        return $plan;
    }

    /** Запрос к ИИ с ответом-JSON. Разовые сбои OpenAI (5xx, обрыв) — ещё две попытки */
    protected function askJson(string $system, string $user): array
    {
        $response = Http::withToken(env('OPENAI_API_KEY'))
            ->timeout(120)
            ->retry(3, 1500, fn ($e) => !($e instanceof \Illuminate\Http\Client\RequestException) || $e->response->serverError())
            ->post(rtrim(env('OPENAI_API_URL'), '/') . '/chat/completions', [
                'model' => 'gpt-4o',
                'temperature' => 0.7,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
            ]);

        if (!$response->ok()) {
            throw new \RuntimeException('AI request failed: ' . $response->status());
        }

        $json = json_decode($response->json('choices.0.message.content') ?? '', true);

        if (!is_array($json)) {
            throw new \RuntimeException('AI returned invalid JSON');
        }

        return $json;
    }

    // Блоки плана, которые можно переделать отдельно, и задания, которые от них
    // зависят: новые слова — новые задания на слова, новый текст — новые
    // вопросы и утверждения по нему
    const BLOCK_TASKS = [
        'material' => ['right_or_wrong', 'choose_the_right_answer'],
        'words' => ['learning_words', 'form_a_word_out_of_the_letters', 'insert_the_missing_letters_in_the_word'],
        'phrases' => ['form_a_sentence_out_of_the_words'],
    ];

    /**
     * «Другой вариант» одного блока плана: текста, слов, фраз или задания.
     * Остальной план (с правками методиста) не меняется. Возвращает [план, ошибки]
     */
    public function regenerate(array $brief, array $language, array $plan, string $block, ?int $taskIndex, ?string $wish, array $known = []): array
    {
        $volume = self::VOLUME[$brief['minutes']];
        $types = $brief['task_types'];
        // Индекс задания — по списку методиста, поэтому подставляем в план как
        // пришёл; в подсказку ИИ — почищенный план
        $plan['words'] = array_values((array) ($plan['words'] ?? []));
        $plan['phrases'] = array_values((array) ($plan['phrases'] ?? []));
        $plan['tasks'] = array_values(array_filter((array) ($plan['tasks'] ?? []), 'is_array'));
        [$clean] = $this->normalize($plan, $types);

        $present = array_column($plan['tasks'], 'type');
        $dependent = array_values(array_intersect(self::BLOCK_TASKS[$block] ?? [], $present));

        if ($block === 'task') {
            $type = $plan['tasks'][$taskIndex]['type'] ?? null;
            if (!$type) {
                throw new \InvalidArgumentException('Unknown task');
            }
            $what = "ONLY task #" . ($taskIndex + 1) . " (type \"{$type}\"). Use the current words, phrases and material of the plan";
            $shape = '{"task": {<the new task, same format and type as in the plan>}}';
        } else {
            $names = [
                'material' => 'ONLY the material (text or dialogue) and its title',
                'words' => 'ONLY the lesson words (make ' . max(count($plan['words']), 4) . ' new words; you may keep a few good ones)',
                'phrases' => 'ONLY the lesson phrases (make ' . max(count($plan['phrases']), 2) . ' phrases)',
            ];
            $what = $names[$block];
            $fields = [
                'material' => '"material": {"title": "...", "paragraphs": ["..."]}',
                'words' => '"words": [{"word": "...", "transcription": "...", "ru": "...", "kk": "..."}]',
                'phrases' => '"phrases": [{"phrase": "...", "ru": "...", "kk": "..."}]',
            ];
            $shape = '{' . $fields[$block] . ($dependent ? ', "tasks": [<new tasks of types ' . implode(', ', $dependent) . ' that fit the new ' . $block . '>]' : '') . '}';
            if ($dependent) {
                $what .= ', and rebuild the tasks that depend on it (' . implode(', ', $dependent) . ')';
            }
        }

        $wishText = $wish ? "\nThe methodologist's wish for the new version: {$wish}" : '';
        $user = "Here is the current lesson plan (the methodologist may have edited it):\n"
            . json_encode($clean, JSON_UNESCAPED_UNICODE)
            . "\n\nWrite a different version of {$what}. Keep everything else as it is.{$wishText}"
            . "\nReturn a JSON object exactly like this: {$shape}";

        $answer = $this->askJson($this->planPrompt($brief, $language, $volume, $types, $known), $user);

        // Подставляем новый блок в план
        if ($block === 'task') {
            if (is_array($answer['task'] ?? null)) {
                $answer['task']['type'] = $plan['tasks'][$taskIndex]['type'];
                $plan['tasks'][$taskIndex] = $answer['task'];
            }
        } else {
            if (isset($answer[$block])) {
                $plan[$block] = $answer[$block];
            }
            foreach ((array) ($answer['tasks'] ?? []) as $newTask) {
                $i = array_search($newTask['type'] ?? null, array_column($plan['tasks'], 'type'), true);
                if ($i !== false && in_array($newTask['type'], $dependent, true)) {
                    $plan['tasks'][$i] = $newTask;
                }
            }
        }

        return $this->normalize($plan, $types);
    }

    protected function planPrompt(array $brief, array $language, array $volume, array $types, array $known = []): string
    {
        $target = $language['en'] ?? 'English';
        $transcription = $language['transcription'] ?? 'IPA transcription';
        $age = $brief['age'] === 'adult' ? 'adults' : "children aged {$brief['age']}";
        // Детям — на «ты» / «сен», взрослым и подросткам — на «вы» / «сіз»
        $address = in_array($brief['age'], ['6-9', '10-13'], true)
            ? 'informally (Russian «ты», Kazakh «сен»)'
            : 'politely (Russian «вы», Kazakh «сіз»)';
        $goal = !empty($brief['goal']) ? "Lesson goal: {$brief['goal']}\n" : '';
        // Уже пройденное в курсе: не давать как новое, повторять
        $knownRule = $known
            ? "- Students already learned these words in earlier lessons of the course: " . implode(', ', $known) . ".\n"
              . "  Do NOT put them into \"words\" as new words. Do reuse some of them in the material, phrases, statements and questions for review.\n"
            : '';

        $taskSpecs = [
            'learning_words' => '{"type":"learning_words","title":"<heading in ' . $target . '>","title_ru":"...","title_kk":"...","words":["<word from words>", ...]} — at least 4 words',
            'form_a_word_out_of_the_letters' => '{"type":"form_a_word_out_of_the_letters","title":"<in ' . $target . '>","title_ru":"...","title_kk":"...","words":[...]} — words of 3+ letters',
            'insert_the_missing_letters_in_the_word' => '{"type":"insert_the_missing_letters_in_the_word","title":"<in ' . $target . '>","title_ru":"...","title_kk":"...","words":[...]} — words of 3+ letters',
            'form_a_sentence_out_of_the_words' => '{"type":"form_a_sentence_out_of_the_words","title":"<in ' . $target . '>","title_ru":"...","title_kk":"...","phrases":["<phrase from phrases>", ...]}',
            'right_or_wrong' => '{"type":"right_or_wrong","title":"<in ' . $target . '>","title_ru":"...","title_kk":"...","statements":[{"text":"<statement in ' . $target . ' about the material text>","ru":"...","kk":"...","answer":true|false}, ...]} — ' . $volume['items'] . ' statements, mix true and false',
            'choose_the_right_answer' => '{"type":"choose_the_right_answer","title":"<in ' . $target . '>","title_ru":"...","title_kk":"...","questions":[{"question":"<in ' . $target . '>","answers":[{"title":"...","is_correct":true|false}, ...]}, ...]} — ' . $volume['items'] . ' questions, 3–4 answers each, exactly one correct',
        ];
        $tasks = implode("\n", array_map(fn ($t) => '  ' . $taskSpecs[$t], $types));

        return <<<PROMPT
You are an expert methodologist who writes {$target} lessons for a language school in Kazakhstan. Students speak Russian or Kazakh.

Create ONE lesson:
Topic: {$brief['topic']}
{$goal}Level: CEFR {$brief['cefr']}
Students: {$age}
Duration: about {$brief['minutes']} minutes

Rules:
- Everything the student learns (words, phrases, text, statements, questions, answers) is in {$target} and fits level {$brief['cefr']} and the age of the students.
- Translations go to "ru" (Russian) and "kk" (Kazakh).
- Every task has "title" (max 60 chars): its heading written in {$target} (NOT in Russian or Kazakh), short and simple enough for level {$brief['cefr']}, in the same lively style as below.
- "title_ru"/"title_kk" (max 60 chars) are a short, lively instruction tied to the lesson topic or the material (its characters, places, situation). Rules for titles:
  * every title in the lesson is different and is built differently — do NOT use the pattern "<task type>: <topic>";
  * never put a lesson word, phrase or answer into a title (the title must not give away the answer);
  * do not reuse stock wording like «Выберите правильный ответ», «Верно или неверно», «Составьте предложение», «Изучите слова», «Выполните задание»;
  * address the student {$address};
  * examples of the style (topic "In a café"): «Что в меню? Знакомимся с новыми словами», «Буквы перепутались — соберите блюдо», «Официант торопился и пропустил буквы», «Помогите Айгерим сделать заказ», «Правду ли говорит Тимур?», «Что выбрала Айгерим на десерт?».
- "transcription": {$transcription} of the word.
- Words are single words or short fixed expressions (max 3 words), no duplicates. Phrases are complete short sentences (3–8 words).
- Tasks may only use words from "words" and phrases from "phrases", copied exactly.
- The material is a short text or dialogue on the topic in {$target} (4–8 paragraphs or lines; for a dialogue start each line with the speaker's name and a colon) that uses the lesson words.
- Content must be appropriate for the students' age.
{$knownRule}
Return a JSON object exactly like this:
{
  "lesson_name": "<lesson title in Russian, max 80 chars>",
  "lesson_description": "<one sentence in Russian, max 100 chars>",
  "material": {"title": "<material title in Russian, max 80 chars>", "paragraphs": ["...", "..."]},
  "words": [{"word": "...", "transcription": "...", "ru": "...", "kk": "..."}],
  "phrases": [{"phrase": "...", "ru": "...", "kk": "..."}],
  "tasks": [
{$tasks}
  ]
}
Make exactly {$volume['words']} words and {$volume['phrases']} phrases, and one task of each listed type in this order.
PROMPT;
    }

    // ================= Проверка плана =================

    /**
     * Почистить план (ответ ИИ или правка методиста): обрезать длинное,
     * убрать пустое, оставить в заданиях только существующие слова и фразы,
     * выбросить задания, в которых не хватает данных.
     * Возвращает [план, ошибки] — ошибки для показа методисту
     */
    public function normalize(array $plan, array $allowedTypes): array
    {
        $str = fn ($v, $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', normalizeQuotes((string) ($v ?? '')))), 0, $max);
        $errors = [];

        $out = [
            'lesson_name' => $str($plan['lesson_name'] ?? '', 100),
            'lesson_description' => $str($plan['lesson_description'] ?? '', 100),
            'material' => [
                'title' => $str($plan['material']['title'] ?? '', 100),
                'paragraphs' => [],
            ],
            'words' => [],
            'phrases' => [],
            'tasks' => [],
        ];

        foreach (array_slice((array) ($plan['material']['paragraphs'] ?? []), 0, 30) as $p) {
            $p = $str($p, 1000);
            if ($p !== '') {
                $out['material']['paragraphs'][] = $p;
            }
        }

        $seen = [];
        foreach ((array) ($plan['words'] ?? []) as $w) {
            $word = $str($w['word'] ?? '', 100);
            $key = mb_strtolower($word);
            if ($word === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out['words'][] = [
                'word' => $word,
                'transcription' => trim($str($w['transcription'] ?? '', 100), '[]/'),
                'ru' => $str($w['ru'] ?? '', 100),
                'kk' => $str($w['kk'] ?? '', 100),
            ];
        }

        $seen = [];
        foreach ((array) ($plan['phrases'] ?? []) as $p) {
            $phrase = $str($p['phrase'] ?? '', 500);
            $key = mb_strtolower($phrase);
            if ($phrase === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out['phrases'][] = ['phrase' => $phrase, 'ru' => $str($p['ru'] ?? '', 500), 'kk' => $str($p['kk'] ?? '', 500)];
        }

        $wordKeys = array_map(fn ($w) => mb_strtolower($w['word']), $out['words']);
        $phraseKeys = array_map(fn ($p) => mb_strtolower($p['phrase']), $out['phrases']);
        $pick = function ($list, $keys, $source) use ($str) {
            $res = [];
            foreach ((array) $list as $item) {
                $i = array_search(mb_strtolower($str($item, 500)), $keys, true);
                if ($i !== false && !in_array($source[$i], $res, true)) {
                    $res[] = $source[$i];
                }
            }
            return $res;
        };
        $wordsText = array_column($out['words'], 'word');
        $phrasesText = array_column($out['phrases'], 'phrase');

        foreach ((array) ($plan['tasks'] ?? []) as $t) {
            $type = $t['type'] ?? '';
            if (!in_array($type, $allowedTypes, true)) {
                continue;
            }

            $task = [
                'type' => $type,
                'title' => $str($t['title'] ?? '', 150),
                'title_ru' => $str($t['title_ru'] ?? '', 150),
                'title_kk' => $str($t['title_kk'] ?? '', 150),
            ];

            if (in_array($type, ['learning_words', 'form_a_word_out_of_the_letters', 'insert_the_missing_letters_in_the_word'], true)) {
                $task['words'] = $pick($t['words'] ?? [], $wordKeys, $wordsText);
                if ($type !== 'learning_words') {
                    // Из одной буквы слово не собрать и букву не пропустить
                    $task['words'] = array_values(array_filter($task['words'], fn ($w) => mb_strlen($w) >= 2));
                }
                $min = $type === 'learning_words' ? 2 : 1;
                if (count($task['words']) < $min) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_words'];
                    continue;
                }
            } elseif ($type === 'form_a_sentence_out_of_the_words') {
                $task['phrases'] = $pick($t['phrases'] ?? [], $phraseKeys, $phrasesText);
                if (!$task['phrases']) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_phrases'];
                    continue;
                }
            } elseif ($type === 'right_or_wrong') {
                $task['statements'] = [];
                foreach ((array) ($t['statements'] ?? []) as $s) {
                    $text = $str($s['text'] ?? '', 500);
                    if ($text === '' || !isset($s['answer'])) {
                        continue;
                    }
                    $task['statements'][] = [
                        'text' => $text,
                        'ru' => $str($s['ru'] ?? '', 500),
                        'kk' => $str($s['kk'] ?? '', 500),
                        'answer' => filter_var($s['answer'], FILTER_VALIDATE_BOOLEAN),
                    ];
                }
                if (count($task['statements']) < 2) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_statements'];
                    continue;
                }
            } elseif ($type === 'choose_the_right_answer') {
                $task['questions'] = [];
                foreach ((array) ($t['questions'] ?? []) as $q) {
                    $question = $str($q['question'] ?? '', 500);
                    $answers = [];
                    foreach ((array) ($q['answers'] ?? []) as $a) {
                        $title = $str($a['title'] ?? '', 300);
                        if ($title !== '') {
                            $answers[] = ['title' => $title, 'is_correct' => filter_var($a['is_correct'] ?? false, FILTER_VALIDATE_BOOLEAN)];
                        }
                    }
                    $correct = count(array_filter($answers, fn ($a) => $a['is_correct']));
                    // Как в ручной форме: минимум 2 ответа, верный есть, но не все верные
                    if ($question !== '' && count($answers) >= 2 && $correct >= 1 && $correct < count($answers)) {
                        $task['questions'][] = ['question' => $question, 'answers' => $answers];
                    }
                }
                if (!$task['questions']) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_questions'];
                    continue;
                }
            }

            $out['tasks'][] = $task;
        }

        return [$out, $errors];
    }

    /** Что обязательно для создания урока — сообщения для методиста */
    public function missingRequired(array $plan): array
    {
        $missing = [];
        if (mb_strlen($plan['lesson_name']) < 2) $missing[] = 'lesson_name';
        if (mb_strlen($plan['lesson_description']) < 2) $missing[] = 'lesson_description';
        foreach ($plan['words'] as $w) {
            if ($w['ru'] === '' || $w['kk'] === '') { $missing[] = 'word_translations'; break; }
        }
        foreach ($plan['phrases'] as $p) {
            if ($p['ru'] === '' || $p['kk'] === '') { $missing[] = 'phrase_translations'; break; }
        }
        foreach ($plan['tasks'] as $t) {
            if ($t['title'] === '' || $t['title_ru'] === '' || $t['title_kk'] === '') { $missing[] = 'task_titles'; break; }
        }
        if (!$plan['tasks'] && !$plan['material']['paragraphs']) $missing[] = 'content';

        return $missing;
    }

    // ================= Создание урока =================

    /** Сколько шагов у создания — для полосы прогресса */
    public function stepsTotal(array $plan): int
    {
        $statements = 0;
        foreach ($plan['tasks'] as $t) {
            $statements += count($t['statements'] ?? []);
        }

        return 1 + count($plan['words']) + count($plan['phrases']) + $statements + 1 + count($plan['tasks']);
    }

    /**
     * Создать урок-черновик по плану. $progress(step, label) вызывается после
     * каждого шага. Возвращает [id урока, типы заданий, которые не удалось
     * создать] — из-за одного задания весь урок не теряется
     */
    public function generate($generation, callable $progress): array
    {
        $brief = $generation->brief;
        $plan = $generation->plan;
        $section = DB::table('course_sections')->where('section_id', $generation->section_id)->first();
        $courseId = DB::table('course_levels')->where('level_id', $section->level_id)->value('course_id');
        $language = app(CourseLanguage::class)->forCourse($courseId);
        $step = 0;

        // 1. Урок-черновик и текстовый материал
        $lesson = new Lesson();
        $lesson->lesson_name = $plan['lesson_name'];
        $lesson->lesson_description = $plan['lesson_description'];
        $lesson->section_id = $section->section_id;
        $lesson->lesson_type_id = $brief['lesson_type_id'];
        $lesson->sort_num = (int) Lesson::where('section_id', $section->section_id)->max('sort_num') + 1;
        $lesson->is_draft = true;
        $lesson->save();

        $generation->lesson_id = $lesson->lesson_id;
        $generation->save();

        if ($plan['material']['paragraphs']) {
            $this->addTextMaterial($lesson->lesson_id, $plan['material']);
        }
        $progress(++$step, 'material');

        // 2. Слова и фразы курса (озвучка — только у новых)
        $wordIds = [];
        foreach ($plan['words'] as $w) {
            $wordIds[mb_strtolower($w['word'])] = $this->wordId($w, $courseId, $brief['voice_id'], $language['code']);
            $progress(++$step, 'words');
        }

        $phraseIds = [];
        foreach ($plan['phrases'] as $p) {
            $phraseIds[mb_strtolower($p['phrase'])] = $this->sentenceId($p['phrase'], $p['ru'], $p['kk'], $courseId, $brief['voice_id'], $language['code']);
            $progress(++$step, 'phrases');
        }

        // Утверждения «верно / неверно» — тоже фразы курса
        $statementIds = [];
        foreach ($plan['tasks'] as $t) {
            foreach ($t['statements'] ?? [] as $s) {
                $statementIds[mb_strtolower($s['text'])] = $this->sentenceId($s['text'], $s['ru'], $s['kk'], $courseId, $brief['voice_id'], $language['code']);
                $progress(++$step, 'phrases');
            }
        }

        // 3. Словарь урока
        if ($wordIds) {
            $this->addLessonDictionary($lesson->lesson_id, $plan['lesson_name'], array_values($wordIds));
        }
        $progress(++$step, 'dictionary');

        // 4. Задания — через обычные обработчики, с их проверкой
        $skipped = [];
        foreach ($plan['tasks'] as $t) {
            try {
                $this->createTask($lesson->lesson_id, $t, $wordIds, $phraseIds, $statementIds);
            } catch (\RuntimeException $e) {
                \Log::warning('AI lesson task skipped: ' . $e->getMessage());
                $skipped[] = $t['type'];
            }
            $progress(++$step, 'tasks');
        }

        return [$lesson->lesson_id, $skipped];
    }

    protected function addTextMaterial(int $lessonId, array $material): void
    {
        // Реплика диалога «Имя: текст» — имя жирным. Всё экранируется
        $html = implode('', array_map(function ($p) {
            if (preg_match('/^([^:]{1,30}):\s*(.+)$/u', $p, $m)) {
                return '<p><b>' . e($m[1]) . ':</b> ' . e($m[2]) . '</p>';
            }
            return '<p>' . e($p) . '</p>';
        }, $material['paragraphs']));

        $type = MaterialType::where('material_type_slug', 'text')->firstOrFail();

        $block = new Block();
        $block->content = $html;
        $block->material_type_id = $type->material_type_id;
        $block->save();

        $item = new LessonMaterial();
        $item->lesson_id = $lessonId;
        $item->annotation = $material['title'] !== '' ? $material['title'] : 'Текст урока';
        $item->block_id = $block->block_id;
        $item->sort_num = LessonMaterial::where('lesson_id', $lessonId)->count() + 1;
        $item->save();
    }

    /** Слово курса: существующее (без учёта регистра) или новое с переводами и озвучкой */
    protected function wordId(array $w, $courseId, $voiceId, $lang): int
    {
        $existing = Dictionary::where('course_id', $courseId)
            ->whereRaw('LOWER(word) = ?', [mb_strtolower($w['word'])])
            ->value('word_id');
        if ($existing) {
            return $existing;
        }

        $word = new Dictionary();
        $word->word = $w['word'];
        $word->transcription = $w['transcription'];
        $word->course_id = $courseId;
        $word->operator_id = auth()->user()->user_id;
        $word->audio_file_id = $this->tts($w['word'], $voiceId, $lang);
        $word->save();

        foreach ([1 => $w['kk'], 2 => $w['ru']] as $langId => $text) {
            $t = new DictionaryTranslate();
            $t->word_translate = $text;
            $t->word_id = $word->word_id;
            $t->lang_id = $langId;
            $t->save();
        }

        return $word->word_id;
    }

    protected function sentenceId(string $text, string $ru, string $kk, $courseId, $voiceId, $lang): int
    {
        $existing = Sentence::where('course_id', $courseId)
            ->whereRaw('LOWER(sentence) = ?', [mb_strtolower($text)])
            ->value('sentence_id');
        if ($existing) {
            return $existing;
        }

        $sentence = new Sentence();
        $sentence->sentence = $text;
        $sentence->course_id = $courseId;
        $sentence->operator_id = auth()->user()->user_id;
        $sentence->audio_file_id = $this->tts($text, $voiceId, $lang);
        $sentence->save();

        foreach ([1 => $kk, 2 => $ru] as $langId => $translate) {
            $t = new SentenceTranslate();
            $t->sentence_translate = $translate;
            $t->sentence_id = $sentence->sentence_id;
            $t->lang_id = $langId;
            $t->save();
        }

        return $sentence->sentence_id;
    }

    /** Озвучка — mp3 в хранилище, запись в files. Как при ручном «Сгенерировать» */
    protected function tts(string $text, $voiceId, string $lang): int
    {
        $response = app(TextToSpeechService::class)
            ->textToSpeech(self::TTS_SERVICE, $text, $voiceId, self::TTS_MODEL, $lang);

        if (!$response || !$response->ok()) {
            throw new \RuntimeException('TTS failed for "' . Str::limit($text, 40) . '"');
        }

        $fileName = uniqid() . '.mp3';
        Storage::put("/public/{$fileName}", $response->body());

        $file = new MediaFile();
        $file->file_name = Str::limit($text, 100, '');
        $file->target = $fileName;
        $file->size = Storage::size("/public/{$fileName}") / 1048576;
        $file->material_type_id = 2;
        $file->save();

        return $file->file_id;
    }

    protected function addLessonDictionary(int $lessonId, string $name, array $wordIds): void
    {
        $category = new LessonDictionaryCategory();
        $category->category_slug = Str::limit($name, 100, '');
        $category->lesson_id = $lessonId;
        $category->operator_id = auth()->user()->user_id;
        $category->sort_num = LessonDictionaryCategory::where('lesson_id', $lessonId)->count() + 1;
        $category->save();

        foreach ([1 => 'Сабақ сөздері', 2 => 'Слова урока'] as $langId => $title) {
            $lang = new LessonDictionaryCategoryLang();
            $lang->category_name = $title;
            $lang->category_id = $category->category_id;
            $lang->lang_id = $langId;
            $lang->save();
        }

        foreach (array_unique($wordIds) as $wordId) {
            $item = new LessonDictionary();
            $item->category_id = $category->category_id;
            $item->word_id = $wordId;
            $item->save();
        }
    }

    /**
     * Задание через обработчик типа: тот же набор полей, что форма отправляет
     * на последнем шаге, — и та же проверка
     */
    protected function createTask(int $lessonId, array $t, array $wordIds, array $phraseIds, array $statementIds): void
    {
        $data = [
            'lesson_id' => $lessonId,
            // task_slug — заголовок в списке заданий урока, на изучаемом языке
            'task_slug' => $t['title'],
            'task_name_kk' => $t['title_kk'],
            'task_name_ru' => $t['title_ru'],
            'max_attempts' => 2,
            'show_on_platform' => 'both',
            'random_order' => 'on',
            'lang' => app()->getLocale(),
        ];

        $words = fn () => array_map(fn ($w) => ['word_id' => $wordIds[mb_strtolower($w)], 'word' => $w], $t['words']);

        switch ($t['type']) {
            case 'learning_words':
                $list = $words();
                $data += [
                    'words_count' => count($list), 'words' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'show_audio_button' => 1, 'play_audio_at_the_begin' => 1, 'play_audio_with_the_correct_answer' => 1,
                    'play_error_sound_with_the_incorrect_answer' => 1, 'show_image' => 0, 'show_word' => 1,
                    'show_transcription' => 1, 'options_num' => min(4, count($list)), 'seconds_per_word' => 15,
                    'in_the_main_lang' => 0,
                ];
                break;

            case 'form_a_word_out_of_the_letters':
                // Ученик собирает удалённые буквы — убираем большую часть
                $list = array_map(function ($w) {
                    $w['removedLetters'] = $this->lettersToRemove($w['word'], 0.67);
                    return $w;
                }, $words());
                $list = array_values(array_filter($list, fn ($w) => $w['removedLetters']));
                $data += [
                    'words_count' => count($list), 'words' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'show_audio_button' => 1, 'play_audio_at_the_begin' => 0, 'play_audio_with_the_correct_answer' => 1,
                    'play_error_sound_with_the_incorrect_answer' => 1, 'show_image' => 0, 'show_transcription' => 1,
                    'show_translate' => 1, 'seconds_per_word' => 30,
                ];
                break;

            case 'insert_the_missing_letters_in_the_word':
                $list = array_map(function ($w) {
                    $w['removedLetters'] = $this->lettersToRemove($w['word'], 0.34);
                    return $w;
                }, $words());
                $list = array_values(array_filter($list, fn ($w) => $w['removedLetters']));
                $data += [
                    'words_count' => count($list), 'words' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'show_audio_button' => 1, 'show_image' => 0, 'show_transcription' => 1, 'show_translate' => 1,
                    'impression_limit' => 3, 'seconds_per_word' => 30,
                ];
                break;

            case 'form_a_sentence_out_of_the_words':
                $list = array_map(fn ($p) => ['sentence_id' => $phraseIds[mb_strtolower($p)], 'sentence' => $p], $t['phrases']);
                $data += [
                    'sentences_count' => count($list), 'sentences' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'play_audio_with_the_correct_answer' => 1, 'play_error_sound_with_the_incorrect_answer' => 1,
                    'seconds_per_sentence' => 40, 'in_the_main_lang' => 0,
                ];
                break;

            case 'right_or_wrong':
                $list = array_map(fn ($s) => [
                    'sentence_id' => $statementIds[mb_strtolower($s['text'])],
                    'sentence' => $s['text'],
                    'answer' => $s['answer'] ? 'True' : 'False',
                    'answer_type' => 0,
                ], $t['statements']);
                $data += [
                    'sentences_count' => count($list), 'sentences' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'play_audio_at_the_begin' => 1, 'play_audio_with_the_correct_answer' => 0,
                    'play_error_sound_with_the_incorrect_answer' => 1, 'show_translate' => 0, 'seconds_per_sentence' => 30,
                ];
                break;

            case 'choose_the_right_answer':
                $data += [
                    'questions_count' => count($t['questions']),
                    'questions' => json_encode($t['questions'], JSON_UNESCAPED_UNICODE),
                    'option_label' => 'with_letters', 'seconds_per_question' => 40,
                ];
                break;
        }

        $handlerClass = self::TASK_TYPES[$t['type']];
        $handler = app($handlerClass);
        $steps = (new \ReflectionMethod($handler, 'stepsCount'));
        $steps->setAccessible(true);
        $data['step'] = $steps->invoke($handler);

        $request = Request::create('/', 'POST', $data);
        $response = $handler->create($request);

        if ($response->status() !== 200) {
            throw new \RuntimeException("Task {$t['type']}: " . json_encode($response->getData(), JSON_UNESCAPED_UNICODE));
        }
    }

    /** Какие буквы убрать: доля $share букв (не пробелы и знаки), хотя бы одна, но не все */
    protected function lettersToRemove(string $word, float $share): array
    {
        $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
        $letters = array_keys(array_filter($chars, fn ($c) => preg_match('/\p{L}/u', $c)));
        if (count($letters) < 2) {
            return [];
        }

        $count = max(1, min(count($letters) - 1, (int) round(count($letters) * $share)));
        shuffle($letters);
        $picked = array_slice($letters, 0, $count);
        sort($picked);

        return $picked;
    }
}
