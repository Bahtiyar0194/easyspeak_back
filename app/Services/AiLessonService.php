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
    // Типы заданий, которые ИИ умеет собирать (без картинок и файлов)
    const TASK_TYPES = [
        'learning_words' => \App\Tasks\LearningWordsTaskHandler::class,
        'form_a_word_out_of_the_letters' => \App\Tasks\FormWordOutOfTheLettersTaskHandler::class,
        'insert_the_missing_letters_in_the_word' => \App\Tasks\MissingLettersTaskHandler::class,
        'form_a_sentence_out_of_the_words' => \App\Tasks\FormSentenceOutOfTheWordsTaskHandler::class,
        'right_or_wrong' => \App\Tasks\RightOrWrongTaskHandler::class,
        'choose_the_right_answer' => \App\Tasks\ChooseTheRightAnswerTaskHandler::class,
        'fill_in_the_blanks_in_the_sentence' => \App\Tasks\FillInTheBlanksInTheSentenceTaskHandler::class,
        'find_an_extra_word' => \App\Tasks\FindAnExtraWordTaskHandler::class,
        'answer_the_questions' => \App\Tasks\AnswerTheQuestionsTaskHandler::class,
        'pronunciation_check' => \App\Tasks\PronunciationCheckTaskHandler::class,
        // Только с картинками к словам (галочка в брифе)
        'match_words_by_pictures' => \App\Tasks\MatchWordsByPicturesTaskHandler::class,
    ];

    // Типы, которым нужны картинки к словам
    const IMAGE_TASKS = ['match_words_by_pictures'];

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

    // «Слова урока» — название категории словаря урока на каждом языке
    const LESSON_WORDS = [
        'kk' => 'Сабақ сөздері',
        'ru' => 'Слова урока',
        'en' => 'Lesson words',
        'uz' => "Dars so'zlari",
        'ky' => 'Сабактын сөздөрү',
    ];

    /**
     * Языки перевода курса (теги). Переводы в плане — поля с этими ключами:
     * слово {"word", "kk", "ru", …}, заголовок задания {"title", "title_kk", "title_ru", …}
     */
    protected $langs = ['kk', 'ru'];

    public function useCourse(?int $courseId): self
    {
        $this->langs = ContentLanguages::tagsForCourse($courseId);

        return $this;
    }

    public function langs(): array
    {
        return $this->langs;
    }

    /** Переводы элемента плана по языкам курса: [tag => текст] */
    protected function trPick(array $src, int $max, callable $str, string $prefix = ''): array
    {
        $out = [];
        foreach ($this->langs as $tag) {
            $out[$prefix . $tag] = $str($src[$prefix . $tag] ?? '', $max);
        }

        return $out;
    }

    /** Есть ли пустой перевод у элемента */
    protected function trMissing(array $item, string $prefix = ''): bool
    {
        foreach ($this->langs as $tag) {
            if (trim((string) ($item[$prefix . $tag] ?? '')) === '') {
                return true;
            }
        }

        return false;
    }

    /** Поля переводов для образца JSON в промпте: "kk":"...","ru":"..." */
    protected function trJson(string $prefix = ''): string
    {
        return implode(',', array_map(fn ($t) => '"' . $prefix . $t . '":"..."', $this->langs));
    }

    /** "kk" — Kazakh (Cyrillic script), "ru" — Russian */
    protected function trNames(string $prefix = ''): string
    {
        return implode(', ', array_map(fn ($t) => '"' . $prefix . $t . '" — ' . ContentLanguages::aiName($t), $this->langs));
    }

    /** Язык служебных названий (урок, материал): язык методиста, если он есть в курсе, иначе русский / первый язык курса */
    protected function mainLang(?string $locale): string
    {
        if ($locale && in_array($locale, $this->langs, true)) {
            return $locale;
        }

        return in_array('ru', $this->langs, true) ? 'ru' : $this->langs[0];
    }

    /** Типы заданий, доступные для языка курса */
    public function availableTaskTypes(array $language): array
    {
        $languages = app(CourseLanguage::class);

        return array_values(array_filter(
            array_keys(self::TASK_TYPES),
            fn ($slug) => $languages->taskTypeSupported($slug, $language)
        ));
    }

    // ================= Бриф =================

    /**
     * Бриф по умолчанию: настройки последнего урока, созданного этим методистом
     * в курсе. Уровень CEFR — как у последнего урока с ИИ на этом уровне курса,
     * иначе по номеру уровня в курсе (1-й — A1, 2-й — A2 …)
     */
    public function briefDefaults($sectionId, int $userId): array
    {
        $section = DB::table('course_sections')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->where('course_sections.section_id', $sectionId)
            ->first(['course_levels.level_id', 'course_levels.course_id']);
        if (!$section) {
            return [];
        }

        $lastBrief = function ($query) {
            $brief = $query->orderByDesc('ai_lesson_generations.generation_id')->value('ai_lesson_generations.brief');
            return $brief ? (json_decode($brief, true) ?: []) : [];
        };
        $inCourse = fn () => DB::table('ai_lesson_generations')
            ->join('course_sections', 'course_sections.section_id', '=', 'ai_lesson_generations.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->where('course_levels.course_id', $section->course_id);

        // Голос не берётся из прошлого брифа: его каждый раз выбирает пользователь
        $defaults = array_intersect_key(
            $lastBrief($inCourse()->where('ai_lesson_generations.user_id', $userId)),
            array_flip(['age', 'minutes', 'lesson_type_id', 'task_types', 'images'])
        );

        $cefr = $lastBrief($inCourse()->where('course_levels.level_id', $section->level_id))['cefr'] ?? null;
        if (!in_array($cefr, self::CEFR, true)) {
            $position = DB::table('course_levels')
                ->where('course_id', $section->course_id)
                ->where('level_id', '<', $section->level_id)
                ->count();
            $cefr = self::CEFR[min($position, count(self::CEFR) - 1)];
        }
        $defaults['cefr'] = $cefr;

        return $defaults;
    }

    /**
     * Подсказки тем для нового урока раздела: 4 темы, которых ещё нет в разделе
     * и уровне, на языке интерфейса методиста
     */
    public function suggestTopics($sectionId, array $language, string $cefr, string $locale): array
    {
        $section = DB::table('course_sections')->where('section_id', $sectionId)->first(['section_name', 'level_id']);
        if (!$section) {
            return [];
        }

        $inSection = DB::table('lessons')->where('section_id', $sectionId)->orderBy('sort_num')->pluck('lesson_name')->all();
        $inLevel = DB::table('lessons')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->where('course_sections.level_id', $section->level_id)
            ->where('lessons.section_id', '!=', $sectionId)
            ->orderByDesc('lessons.lesson_id')
            ->limit(40)
            ->pluck('lessons.lesson_name')
            ->all();

        $interface = ContentLanguages::aiName($locale);
        $list = fn ($a) => $a ? '- ' . implode("\n- ", $a) : '(none)';
        $system = "You help a methodologist plan the next lesson of a {$language['en']} course (CEFR {$cefr}).\n"
            . "Section: \"{$section->section_name}\".\n"
            . "Lessons already in this section:\n" . $list($inSection) . "\n"
            . "Lessons in other sections of this level:\n" . $list($inLevel) . "\n\n"
            . "Suggest 4 topics for the NEXT lesson of this section: they continue the section logically, do not repeat existing lessons, "
            . "suit CEFR {$cefr}, are concrete and everyday (e.g. \"At the café\", \"My daily routine\"). "
            . "Write each topic in {$interface}: a short title of 1–4 words, no colon, no subtitle, no numbering, no quotes.\n"
            . 'Answer JSON: {"topics": ["…", "…", "…", "…"]}';

        $json = $this->askJson($system, 'Suggest the topics now.', 'gpt-4o-mini');

        return collect($json['topics'] ?? [])
            ->filter(fn ($t) => is_string($t))
            ->map(fn ($t) => mb_substr(trim($t, " \t\n\"«»."), 0, 60))
            ->filter(fn ($t) => mb_strlen($t) >= 3)
            ->unique(fn ($t) => mb_strtolower($t))
            ->take(4)
            ->values()
            ->all();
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

        return $this->fillMissingTitles($plan, $language);
    }

    /**
     * ИИ иногда пропускает поля: название задания (на изучаемом языке, ru, kk)
     * или перевод слова / фразы. Дописываем только пустые — одним коротким запросом
     */
    public function fillMissingTitles(array $plan, array $language): array
    {
        $need = [];
        $refs = [];
        $add = function (string $id, array $item, array $ref) use (&$need, &$refs) {
            $need[] = ['id' => $id] + $item;
            $refs[$id] = $ref;
        };
        $empty = fn ($v) => trim((string) $v) === '';

        $tr = fn ($item, $prefix = '') => array_intersect_key($item, array_flip(array_map(fn ($t) => $prefix . $t, $this->langs)));

        foreach ($plan['words'] as $i => $w) {
            if ($this->trMissing($w)) {
                $add("w$i", ['kind' => 'word', 'text' => $w['word']] + $tr($w), ['words', $i]);
            }
        }
        foreach ($plan['phrases'] as $i => $p) {
            if ($this->trMissing($p)) {
                $add("p$i", ['kind' => 'phrase', 'text' => $p['phrase']] + $tr($p), ['phrases', $i]);
            }
        }
        foreach ($plan['tasks'] as $i => $t) {
            if ($empty($t['title']) || $this->trMissing($t, 'title_')) {
                $add("t$i", ['kind' => 'task', 'type' => $t['type'], 'title' => $t['title']] + $tr($t, 'title_'), ['tasks', $i]);
            }
            foreach ($t['sections'] ?? [] as $si => $sec) {
                foreach ($sec['words'] as $wi => $w) {
                    if ($this->trMissing($w)) {
                        $add("s{$i}_{$si}_{$wi}", ['kind' => 'word', 'text' => $w['word']] + $tr($w), ['tasks', $i, 'sections', $si, 'words', $wi]);
                    }
                }
                if ($this->trMissing($sec['extra'])) {
                    $add("e{$i}_{$si}", ['kind' => 'word', 'text' => $sec['extra']['word']] + $tr($sec['extra']), ['tasks', $i, 'sections', $si, 'extra']);
                }
            }
        }
        if (!$need) {
            return $plan;
        }

        $target = $language['en'] ?? 'English';
        try {
            $answer = $this->askJson(
                "You complete a {$target} lesson \"{$plan['lesson_name']}\" for a language school. "
                . "Fill in ONLY the empty fields of the items. For words and phrases the translations are: " . $this->trNames() . ". "
                . "For tasks: \"title\" is a short heading in {$target}; " . $this->trNames('title_') . " are a short lively instruction in that language (max 60 chars), without answers. "
                . "Keep non-empty fields unchanged.",
                "Items:\n" . json_encode($need, JSON_UNESCAPED_UNICODE)
                . "\nReturn JSON: {\"items\": [{\"id\": \"...\", <the filled fields>}]}"
            );
        } catch (\Throwable $e) {
            \Log::warning('AI plan fields fill failed: ' . $e->getMessage());
            return $plan;
        }

        foreach ((array) ($answer['items'] ?? []) as $fix) {
            $ref = $refs[$fix['id'] ?? ''] ?? null;
            if (!$ref) {
                continue;
            }
            $node = &$plan;
            foreach ($ref as $key) {
                $node = &$node[$key];
            }
            $fields = array_merge($this->langs, ['title'], array_map(fn ($t) => 'title_' . $t, $this->langs));
            foreach ($fields as $field) {
                $value = mb_substr(trim((string) ($fix[$field] ?? '')), 0, in_array($field, $this->langs, true) ? 500 : 150);
                if (array_key_exists($field, $node) && $empty($node[$field]) && $value !== '') {
                    $node[$field] = $value;
                }
            }
            unset($node);
        }

        return $plan;
    }

    /** Запрос к ИИ с ответом-JSON. Разовые сбои OpenAI (5xx, обрыв) — ещё две попытки */
    protected function askJson(string $system, string $user, string $model = 'gpt-4o'): array
    {
        $response = Http::withToken(config('services.openai.key'))
            ->timeout(120)
            ->retry(3, 1500, fn ($e) => !($e instanceof \Illuminate\Http\Client\RequestException) || $e->response->serverError())
            ->post(rtrim(config('services.openai.url'), '/') . '/chat/completions', [
                'model' => $model,
                'temperature' => 0.7,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
            ]);

        \App\Services\AiUsage::openaiChat($response, $model, 'ai_lesson_create');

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
        'material' => ['right_or_wrong', 'choose_the_right_answer', 'answer_the_questions'],
        'words' => ['learning_words', 'form_a_word_out_of_the_letters', 'insert_the_missing_letters_in_the_word', 'find_an_extra_word', 'match_words_by_pictures'],
        'phrases' => ['form_a_sentence_out_of_the_words', 'fill_in_the_blanks_in_the_sentence', 'pronunciation_check'],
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
                'words' => '"words": [{"word": "...", "transcription": "...", ' . $this->trJson() . (!empty($brief['images']) ? ', "picture": true|false' : '') . '}]',
                'phrases' => '"phrases": [{"phrase": "...", ' . $this->trJson() . '}]',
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

        [$plan, $errors] = $this->normalize($plan, $types);

        return [$this->fillMissingTitles($plan, $language), $errors];
    }

    protected function planPrompt(array $brief, array $language, array $volume, array $types, array $known = []): string
    {
        $target = $language['en'] ?? 'English';
        $transcription = $language['transcription'] ?? 'IPA transcription';
        $age = $brief['age'] === 'adult' ? 'adults' : "children aged {$brief['age']}";
        // Детям — на «ты» / «сен», взрослым и подросткам — на «вы» / «сіз»
        $address = in_array($brief['age'], ['6-9', '10-13'], true)
            ? 'informally (e.g. Russian «ты», Kazakh «сен», Uzbek «sen», Kyrgyz «сен»)'
            : 'politely (e.g. Russian «вы», Kazakh «сіз», Uzbek «siz», Kyrgyz «сиз»)';
        // Языки учеников = языки перевода курса; служебные названия — на языке методиста
        $studentLangs = implode(' or ', array_map(fn ($t) => ContentLanguages::aiName($t), $this->langs));
        $main = ContentLanguages::aiName($this->mainLang($brief['locale'] ?? null));
        $title = fn () => '"title":"<heading in ' . $target . '>",' . $this->trJson('title_');
        $tr = $this->trJson();
        $goal = !empty($brief['goal']) ? "Lesson goal: {$brief['goal']}\n" : '';
        // Уже пройденное в курсе: не давать как новое, повторять
        $knownRule = $known
            ? "- Students already learned these words in earlier lessons of the course: " . implode(', ', $known) . ".\n"
              . "  Do NOT put them into \"words\" as new words. Do reuse some of them in the material, phrases, statements and questions for review.\n"
            : '';

        // «Лишнее слово»: групп по 3 слова урока — сколько позволяет число слов
        $extraSections = max(2, min(3, intdiv($volume['words'], 3)));

        // Картинки к словам: ИИ отмечает слова, которые можно нарисовать
        $pictureField = !empty($brief['images']) ? ', "picture": true|false' : '';
        $pictureRule = !empty($brief['images'])
            ? "- \"picture\": true if the word can be clearly drawn as a picture for a flashcard (objects, animals, food, people, places, clear actions), false for abstract words, greetings, function words.\n"
            : '';

        $taskSpecs = [
            'learning_words' => '{"type":"learning_words",' . $title() . ',"words":["<word from words>", ...]} — at least 4 words',
            'form_a_word_out_of_the_letters' => '{"type":"form_a_word_out_of_the_letters",' . $title() . ',"words":[...]} — words of 3+ letters',
            'insert_the_missing_letters_in_the_word' => '{"type":"insert_the_missing_letters_in_the_word",' . $title() . ',"words":[...]} — words of 3+ letters',
            'form_a_sentence_out_of_the_words' => '{"type":"form_a_sentence_out_of_the_words",' . $title() . ',"phrases":["<phrase from phrases>", ...]}',
            'right_or_wrong' => '{"type":"right_or_wrong",' . $title() . ',"statements":[{"text":"<statement in ' . $target . ' about the material text>",' . $tr . ',"answer":true|false}, ...]} — ' . $volume['items'] . ' statements, mix true and false',
            'choose_the_right_answer' => '{"type":"choose_the_right_answer",' . $title() . ',"questions":[{"question":"<in ' . $target . '>","answers":[{"title":"...","is_correct":true|false}, ...]}, ...]} — ' . $volume['items'] . ' questions, 3–4 answers each, exactly one correct',
            'fill_in_the_blanks_in_the_sentence' => '{"type":"fill_in_the_blanks_in_the_sentence",' . $title() . ',"items":[{"phrase":"<phrase from phrases>","answer":"<ONE word of this phrase, exactly as written in it, without punctuation>","options":["<wrong word>", "<wrong word>"]}, ...]} — at least 2 items (different phrases). Test GRAMMAR: blank a verb, auxiliary, pronoun, preposition, article or question word (not a noun), and give 2–3 wrong forms that make the sentence grammatically wrong (e.g. "I ___ like a coffee." answer "would", wrong "will", "am"; "___ is your name?" answer "What", wrong "Who", "Where"). Never offer a word that would also give a correct sentence',
            'find_an_extra_word' => '{"type":"find_an_extra_word",' . $title() . ',"sections":[{"words":[{"word":"...","transcription":"...",' . $tr . '}, x3],"extra":{"word":"...","transcription":"...",' . $tr . '}}, ...]} — exactly ' . $extraSections . ' sections; in each, 3 words of ONE real category that a child would name (drinks, family members, jobs, colours, action verbs…) and 1 extra word of a clearly different category; all in ' . $target . '. Use a lesson word only where it truly fits the category — it is better to add simple level words than to force a lesson word into a wrong group; each section has a different category',
            'answer_the_questions' => '{"type":"answer_the_questions",' . $title() . ',"questions":[{"question":"<open question in ' . $target . ' about the material or the student\'s own life on the topic>",' . $tr . '}, ...]} — ' . $volume['items'] . ' questions, each answerable in one short sentence at level ' . $brief['cefr'],
            'match_words_by_pictures' => '{"type":"match_words_by_pictures",' . $title() . ',"words":["<word from words with picture: true>", ...]} — 3–6 words that have pictures',
            'pronunciation_check' => '{"type":"pronunciation_check",' . $title() . ',"phrases":["<phrase from phrases>", ...]} — the student reads them aloud; 2–4 phrases',
        ];
        $tasks = implode("\n", array_map(fn ($t) => '  ' . $taskSpecs[$t], $types));

        return <<<PROMPT
You are an expert methodologist who writes {$target} lessons for a language school. Students speak {$studentLangs}.

Create ONE lesson:
Topic: {$brief['topic']}
{$goal}Level: CEFR {$brief['cefr']}
Students: {$age}
Duration: about {$brief['minutes']} minutes

Rules:
- Everything the student learns (words, phrases, text, statements, questions, answers) is in {$target} and fits level {$brief['cefr']} and the age of the students.
- Translations go to these fields: {$this->trNames()}.
- Every task has "title" (max 60 chars): its heading written in {$target} (NOT in the students' languages), short and simple enough for level {$brief['cefr']}, in the same lively style as below.
- {$this->trNames('title_')} (max 60 chars each) are a short, lively instruction in that language, tied to the lesson topic or the material (its characters, places, situation). Rules for titles:
  * every title in the lesson is different and is built differently — do NOT use the pattern "<task type>: <topic>";
  * never put a lesson word, phrase or answer into a title (the title must not give away the answer);
  * do not reuse stock wording like «Выберите правильный ответ», «Верно или неверно», «Составьте предложение», «Изучите слова», «Выполните задание»;
  * address the student {$address};
  * examples of the style in Russian (topic "In a café"; write the same way in every language): «Что в меню? Знакомимся с новыми словами», «Буквы перепутались — соберите блюдо», «Официант торопился и пропустил буквы», «Помогите Айгерим сделать заказ», «Правду ли говорит Тимур?», «Что выбрала Айгерим на десерт?».
- "transcription": {$transcription} of the word.
- Words are single words or short fixed expressions (max 3 words), no duplicates. Phrases are complete short sentences (3–8 words).
- Tasks may only use words from "words" and phrases from "phrases", copied exactly.
- The material is a short text or dialogue on the topic in {$target} (4–8 paragraphs or lines; for a dialogue start each line with the speaker's name and a colon) that uses the lesson words.
- Content must be appropriate for the students' age.
{$knownRule}{$pictureRule}
Return a JSON object exactly like this:
{
  "lesson_name": "<lesson title in {$main}, max 80 chars>",
  "lesson_description": "<one sentence in {$main}, max 100 chars>",
  "material": {"title": "<material title in {$main}, max 80 chars>", "paragraphs": ["...", "..."]},
  "words": [{"word": "...", "transcription": "...", {$tr}{$pictureField}}],
  "phrases": [{"phrase": "...", {$tr}}],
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
            ] + $this->trPick($w, 100, $str) + [
                // Рисовать ли картинку (если в брифе включены картинки)
                'picture' => filter_var($w['picture'] ?? false, FILTER_VALIDATE_BOOLEAN),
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
            $out['phrases'][] = ['phrase' => $phrase] + $this->trPick($p, 500, $str);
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
            ] + $this->trPick($t, 150, $str, 'title_');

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
                    $task['statements'][] = ['text' => $text] + $this->trPick($s, 500, $str) + [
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
            } elseif ($type === 'match_words_by_pictures') {
                // Только слова с картинкой
                $withPicture = array_column(array_filter($out['words'], fn ($w) => $w['picture']), 'word');
                $task['words'] = array_values(array_intersect($pick($t['words'] ?? [], $wordKeys, $wordsText), $withPicture));
                if (count($task['words']) < 2) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_words'];
                    continue;
                }
            } elseif ($type === 'pronunciation_check') {
                $task['phrases'] = $pick($t['phrases'] ?? [], $phraseKeys, $phrasesText);
                if (!$task['phrases']) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_phrases'];
                    continue;
                }
            } elseif ($type === 'fill_in_the_blanks_in_the_sentence') {
                // Пропуск — одно слово фразы; варианты — неверные слова
                $task['items'] = [];
                $used = [];
                foreach ((array) ($t['items'] ?? []) as $item) {
                    $i = array_search(mb_strtolower($str($item['phrase'] ?? '', 500)), $phraseKeys, true);
                    if ($i === false || isset($used[$i])) {
                        continue;
                    }
                    $phrase = $phrasesText[$i];
                    $index = $this->blankIndex($phrase, $str($item['answer'] ?? '', 100));
                    if ($index === null) {
                        continue;
                    }
                    $answer = $this->bareWord(explode(' ', $phrase)[$index]);
                    $options = [];
                    foreach ((array) ($item['options'] ?? []) as $o) {
                        $o = $this->bareWord($str($o, 100));
                        if ($o !== '' && mb_strtolower($o) !== mb_strtolower($answer) && !in_array(mb_strtolower($o), array_map('mb_strtolower', $options), true)) {
                            $options[] = $o;
                        }
                    }
                    if (!$options) {
                        continue;
                    }
                    $used[$i] = true;
                    $task['items'][] = ['phrase' => $phrase, 'answer' => $answer, 'options' => array_slice($options, 0, 4)];
                }
                // Обработчик требует минимум две фразы
                if (count($task['items']) < 2) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_phrases'];
                    continue;
                }
            } elseif ($type === 'answer_the_questions') {
                $task['questions'] = [];
                foreach ((array) ($t['questions'] ?? []) as $q) {
                    $question = $str($q['question'] ?? '', 500);
                    if ($question !== '') {
                        $task['questions'][] = ['question' => $question] + $this->trPick($q, 500, $str);
                    }
                }
                if (!$task['questions']) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_questions'];
                    continue;
                }
            } elseif ($type === 'find_an_extra_word') {
                // Группы из слов урока и лишнее слово (может быть не из урока)
                $task['sections'] = [];
                // Слово группы: строка (слово урока) или {word, transcription, kk, ru, …}.
                // Слово урока берём из урока с его переводами
                $wordOf = function ($w) use ($str, $wordKeys, $out) {
                    $w = is_array($w) ? $w : ['word' => $w];
                    $word = $str($w['word'] ?? '', 100);
                    if ($word === '') {
                        return null;
                    }
                    $i = array_search(mb_strtolower($word), $wordKeys, true);
                    return $i !== false ? $out['words'][$i] : [
                        'word' => $word,
                        'transcription' => trim($str($w['transcription'] ?? '', 100), '[]/'),
                    ] + $this->trPick($w, 100, $str);
                };
                foreach ((array) ($t['sections'] ?? []) as $sec) {
                    $group = [];
                    foreach ((array) ($sec['words'] ?? []) as $w) {
                        $w = $wordOf($w);
                        if ($w && !in_array(mb_strtolower($w['word']), array_map(fn ($x) => mb_strtolower($x['word']), $group), true)) {
                            $group[] = $w;
                        }
                    }
                    $extra = $wordOf($sec['extra'] ?? null);
                    if (count($group) < 2 || !$extra || in_array(mb_strtolower($extra['word']), array_map(fn ($x) => mb_strtolower($x['word']), $group), true)) {
                        continue;
                    }
                    $task['sections'][] = ['words' => array_slice($group, 0, 4), 'extra' => $extra];
                }
                // Обработчик требует минимум две группы
                if (count($task['sections']) < 2) {
                    $errors[] = ['type' => $type, 'error' => 'not_enough_words'];
                    continue;
                }
            }

            $out['tasks'][] = $task;
        }

        return [$out, $errors];
    }

    /** Слово без знаков препинания по краям: «güneşli.» → «güneşli» */
    protected function bareWord(string $token): string
    {
        return preg_replace('/^[\p{P}\p{S}]+|[\p{P}\p{S}]+$/u', '', trim($token));
    }

    /** Номер слова фразы (по пробелам, как в обработчике), которое ИИ выбрал пропуском */
    protected function blankIndex(string $phrase, string $answer): ?int
    {
        $answer = mb_strtolower($this->bareWord($answer));
        if ($answer === '') {
            return null;
        }
        foreach (explode(' ', $phrase) as $i => $token) {
            if (mb_strtolower($this->bareWord($token)) === $answer) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Неверный вариант в том же виде, что и слово во фразе: с теми же знаками
     * по краям и заглавной буквой — иначе вариант выдаёт ответ
     */
    protected function optionLike(string $token, string $option): string
    {
        preg_match('/^([\p{P}\p{S}]*)(.*?)([\p{P}\p{S}]*)$/u', $token, $m);
        $core = $m[2] ?? $token;
        $first = mb_substr($core, 0, 1);
        if ($first !== '' && $first !== mb_strtolower($first)) {
            $option = mb_strtoupper(mb_substr($option, 0, 1)) . mb_substr($option, 1);
        }

        return ($m[1] ?? '') . $option . ($m[3] ?? '');
    }

    /** Что обязательно для создания урока — сообщения для методиста */
    public function missingRequired(array $plan): array
    {
        $missing = [];
        if (mb_strlen($plan['lesson_name']) < 2) $missing[] = 'lesson_name';
        if (mb_strlen($plan['lesson_description']) < 2) $missing[] = 'lesson_description';
        foreach ($plan['words'] as $w) {
            if ($this->trMissing($w)) { $missing[] = 'word_translations'; break; }
        }
        foreach ($plan['phrases'] as $p) {
            if ($this->trMissing($p)) { $missing[] = 'phrase_translations'; break; }
        }
        foreach ($plan['tasks'] as $t) {
            if ($t['title'] === '' || $this->trMissing($t, 'title_')) { $missing[] = 'task_titles'; break; }
        }
        // Лишние слова не из урока попадут в словарь курса — нужны переводы
        foreach ($plan['tasks'] as $t) {
            foreach ($t['sections'] ?? [] as $sec) {
                foreach (array_merge($sec['words'], [$sec['extra']]) as $w) {
                    if ($this->trMissing($w)) { $missing[] = 'word_translations'; break 3; }
                }
            }
        }
        $missing = array_values(array_unique($missing));
        if (!$plan['tasks'] && !$plan['material']['paragraphs']) $missing[] = 'content';

        return $missing;
    }

    // ================= Создание урока =================

    /**
     * Шаги создания по порядку — так же, как их проходит generate():
     * [[этап, сколько шагов], …]. Из них — полоса прогресса и список этапов
     */
    protected function stepSegments(array $plan, array $brief = []): array
    {
        $segments = [['material', 1], ['words', count($plan['words'])]];
        if (!empty($brief['images'])) {
            $segments[] = ['images', count(array_filter($plan['words'], fn ($w) => !empty($w['picture'])))];
        }
        $segments[] = ['phrases', count($plan['phrases'])];
        // Утверждения, вопросы и слова групп «лишнего слова» тоже озвучиваются
        foreach ($plan['tasks'] as $t) {
            $segments[] = ['phrases', count($t['statements'] ?? [])];
        }
        foreach ($plan['tasks'] as $t) {
            if ($t['type'] === 'answer_the_questions') {
                $segments[] = ['phrases', count($t['questions'])];
            }
            $segments[] = ['words', array_sum(array_map(fn ($sec) => count($sec['words']) + 1, $t['sections'] ?? []))];
        }
        $segments[] = ['dictionary', 1];
        $segments[] = ['tasks', count($plan['tasks'])];

        return $segments;
    }

    /** Сколько шагов у создания — для полосы прогресса */
    public function stepsTotal(array $plan, array $brief = []): int
    {
        return array_sum(array_column($this->stepSegments($plan, $brief), 1));
    }

    /**
     * Этапы создания для методиста: текст, слова, картинки, фразы, задания —
     * сколько сделано из скольких (словарь урока — часть «слов»)
     */
    public function stages(array $plan, array $brief, int $progress): array
    {
        $stages = [];
        foreach (['material', 'words', 'images', 'phrases', 'tasks'] as $key) {
            $stages[$key] = ['key' => $key, 'done' => 0, 'total' => 0];
        }
        $left = $progress;
        $current = null; // этап, который идёт сейчас (слова «лишнего» озвучиваются после фраз)
        foreach ($this->stepSegments($plan, $brief) as [$label, $count]) {
            $key = $label === 'dictionary' ? 'words' : $label;
            $done = min($count, max(0, $left));
            if ($current === null && $done < $count) {
                $current = $key;
            }
            $left -= $count;
            $stages[$key]['total'] += $count;
            $stages[$key]['done'] += $done;
        }
        foreach ($stages as $key => $s) {
            $stages[$key]['active'] = $key === $current;
        }

        return array_values(array_filter($stages, fn ($s) => $s['total'] > 0));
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
        $this->useCourse((int) $courseId);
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

        // Картинки к словам, которые можно нарисовать. Уже есть в словаре курса —
        // не рисуем заново; не получилось — урок создаётся без этой картинки
        $images = !empty($brief['images']);
        if ($images) {
            $painter = app(WordImageService::class);
            $audience = ($brief['age'] ?? 'adult') === 'adult' ? 'adults' : 'children';
            foreach ($plan['words'] as $w) {
                if (empty($w['picture'])) {
                    continue;
                }
                $id = $wordIds[mb_strtolower($w['word'])];
                if (!Dictionary::where('word_id', $id)->whereNull('image_file_id')->exists()) {
                    $progress(++$step, 'images');
                    continue;
                }
                try {
                    // Подсказка художнику — перевод слова (русский, иначе первый язык курса)
                    $meaning = $w['ru'] ?? $w[$this->langs[0]] ?? '';
                    $fileId = $painter->store(
                        \App\Services\AiUsage::during('ai_lesson_images', fn () => $painter->generate($w['word'], $language['en'] ?? 'English', $meaning, $audience)),
                        $w['word']
                    );
                    Dictionary::where('word_id', $id)->update(['image_file_id' => $fileId]);
                } catch (\Throwable $e) {
                    \Log::warning('AI lesson word image skipped: ' . $e->getMessage());
                }
                $progress(++$step, 'images');
            }
        }

        $phraseIds = [];
        foreach ($plan['phrases'] as $p) {
            $phraseIds[mb_strtolower($p['phrase'])] = $this->sentenceId($p['phrase'], $p, $courseId, $brief['voice_id'], $language['code']);
            $progress(++$step, 'phrases');
        }

        // Утверждения «верно / неверно» — тоже фразы курса
        $statementIds = [];
        foreach ($plan['tasks'] as $t) {
            foreach ($t['statements'] ?? [] as $s) {
                $statementIds[mb_strtolower($s['text'])] = $this->sentenceId($s['text'], $s, $courseId, $brief['voice_id'], $language['code']);
                $progress(++$step, 'phrases');
            }
        }

        // Вопросы «ответь на вопросы» — фразы курса; слова групп «лишнего
        // слова» не из урока — слова курса (в словарь урока не попадают)
        $extraIds = [];
        foreach ($plan['tasks'] as $t) {
            if ($t['type'] === 'answer_the_questions') {
                foreach ($t['questions'] as $q) {
                    $statementIds[mb_strtolower($q['question'])] = $this->sentenceId($q['question'], $q, $courseId, $brief['voice_id'], $language['code']);
                    $progress(++$step, 'phrases');
                }
            }
            foreach ($t['sections'] ?? [] as $sec) {
                foreach (array_merge($sec['words'], [$sec['extra']]) as $w) {
                    $key = mb_strtolower($w['word']);
                    $extraIds[$key] = $wordIds[$key] ?? $extraIds[$key] ?? $this->wordId($w, $courseId, $brief['voice_id'], $language['code']);
                    $progress(++$step, 'words');
                }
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
                $this->createTask($lesson->lesson_id, $t, $wordIds + $extraIds, $phraseIds, $statementIds, $images);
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

        // Переводы на языки курса ($w[tag]); на остальные — запасные копии
        ContentLanguages::saveMap('dictionary_translate', $word->word_id, (int) $courseId, $w, 'word_translate');

        return $word->word_id;
    }

    /** Фраза курса; $tr — элемент плана с переводами по тегам языков */
    protected function sentenceId(string $text, array $tr, $courseId, $voiceId, $lang): int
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

        ContentLanguages::saveMap('sentences_translate', $sentence->sentence_id, (int) $courseId, $tr, 'sentence_translate');

        return $sentence->sentence_id;
    }

    /** Озвучка — mp3 в хранилище, запись в files. Как при ручном «Сгенерировать» */
    protected function tts(string $text, $voiceId, string $lang): int
    {
        $response = \App\Services\AiUsage::during('ai_lesson_audio', fn () => app(TextToSpeechService::class)
            ->textToSpeech(self::TTS_SERVICE, $text, $voiceId, self::TTS_MODEL, $lang));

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

        // «Слова урока» на языках курса (остальные — запасные копии)
        ContentLanguages::saveMap('lesson_dictionary_category_lang', $category->category_id, ContentLanguages::courseIdForLesson($lessonId), self::LESSON_WORDS, 'category_name');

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
    protected function createTask(int $lessonId, array $t, array $wordIds, array $phraseIds, array $statementIds, bool $images = false): void
    {
        $data = [
            'lesson_id' => $lessonId,
            // task_slug — заголовок в списке заданий урока, на изучаемом языке
            'task_slug' => $t['title'],
            'max_attempts' => 2,
            'show_on_platform' => 'both',
            'random_order' => 'on',
            'lang' => app()->getLocale(),
        ];
        // Инструкция задания на языках курса: task_name_kk, task_name_ru, …
        foreach ($this->langs as $tag) {
            $data['task_name_' . $tag] = $t['title_' . $tag] ?? '';
        }

        $words = fn () => array_map(fn ($w) => ['word_id' => $wordIds[mb_strtolower($w)], 'word' => $w], $t['words']);

        switch ($t['type']) {
            case 'learning_words':
                $list = $words();
                $data += [
                    'words_count' => count($list), 'words' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'show_audio_button' => 1, 'play_audio_at_the_begin' => 1, 'play_audio_with_the_correct_answer' => 1,
                    'play_error_sound_with_the_incorrect_answer' => 1, 'show_image' => (int) $images, 'show_word' => 1,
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
                    'play_error_sound_with_the_incorrect_answer' => 1, 'show_image' => (int) $images, 'show_transcription' => 1,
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
                    'show_audio_button' => 1, 'show_image' => (int) $images, 'show_transcription' => 1, 'show_translate' => 1,
                    // impression_limit — сколько слов показать ученику, 0 — все
                    'impression_limit' => 0, 'seconds_per_word' => 30,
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

            case 'fill_in_the_blanks_in_the_sentence':
                // Один пропуск с вариантами; первый вариант — правильный (как в ручной форме)
                $list = array_map(function ($item) use ($phraseIds) {
                    $index = $this->blankIndex($item['phrase'], $item['answer']);
                    $token = explode(' ', $item['phrase'])[$index];
                    return [
                        'sentence_id' => $phraseIds[mb_strtolower($item['phrase'])],
                        'sentence' => $item['phrase'],
                        'removedWordIndex' => $index,
                        'removedWordOptions' => array_merge([$token], array_map(fn ($o) => $this->optionLike($token, $o), $item['options'])),
                    ];
                }, $t['items']);
                $data += [
                    'sentences_count' => count($list), 'sentences' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'find_word_option' => 'with_options', 'impression_limit' => 0, 'seconds_per_sentence' => 40,
                ];
                break;

            case 'match_words_by_pictures':
                // Только слова, у которых картинка действительно есть
                $list = array_values(array_filter($words(), fn ($w) => Dictionary::where('word_id', $w['word_id'])->whereNotNull('image_file_id')->exists()));
                if (count($list) < 2) {
                    throw new \RuntimeException('Task match_words_by_pictures: not enough words with images');
                }
                $data += [
                    'words_count' => count($list), 'words' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'show_audio_button' => 1, 'show_transcription' => 0, 'show_translate' => 0,
                    'impression_limit' => 0, 'seconds_per_word' => 20, 'match_words_by_pictures_option' => 'match_by_number',
                ];
                break;

            case 'pronunciation_check':
                $list = array_map(fn ($p) => ['sentence_id' => $phraseIds[mb_strtolower($p)], 'sentence' => $p], $t['phrases']);
                $data += [
                    'sentences_count' => count($list), 'sentences' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'show_audio_button' => 1, 'show_translate' => 1, 'impression_limit' => 0, 'seconds_per_sentence' => 40,
                ];
                break;

            case 'answer_the_questions':
                // Ответ текстом, проверяет ИИ
                $list = array_map(fn ($q) => [
                    'sentence_id' => $statementIds[mb_strtolower($q['question'])],
                    'checking_by' => 'by_ai',
                ], $t['questions']);
                $data += [
                    'questions_count' => count($list), 'questions' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'answer_the_questions_option' => 'text', 'impression_limit' => 0,
                    'seconds_per_question' => 120, 'max_answer_attempts' => 2,
                ];
                break;

            case 'find_an_extra_word':
                $list = array_map(fn ($sec) => ['words' => array_merge(
                    array_map(fn ($w) => ['word_id' => $wordIds[mb_strtolower($w['word'])], 'target' => 'false'], $sec['words']),
                    [['word_id' => $wordIds[mb_strtolower($sec['extra']['word'])], 'target' => 'true']]
                )], $t['sections']);
                $data += [
                    'sections_count' => count($list), 'sections' => json_encode($list, JSON_UNESCAPED_UNICODE),
                    'show_audio_button' => 1, 'impression_limit' => 0, 'seconds_per_section' => 20,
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
