<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Языки перевода курса (course_languages) и «запасные» строки переводов.
 *
 * Методист заполняет переводы только на языках курса. Чтобы все выборки
 * по `*.lang_id = язык пользователя` работали без изменений, у каждой
 * записи есть строка на КАЖДОМ языке из `languages`: на языках, которых
 * в курсе нет, лежит копия (is_fallback = 1) русского перевода, а если
 * русского в курсе нет — первого языка курса. После любой записи перевода
 * вызывайте sync() / syncCourse()
 */
class ContentLanguages
{
    /** Таблица переводов → [внешний ключ, текстовые колонки] */
    public const TABLES = [
        'courses_lang' => ['course_id', ['course_name', 'course_description', 'course_content']],
        'course_levels_lang' => ['level_id', ['level_name', 'level_description']],
        'tasks_lang' => ['task_id', ['task_name', 'task_description']],
        'dictionary_translate' => ['word_id', ['word_translate']],
        'sentences_translate' => ['sentence_id', ['sentence_translate']],
        'lesson_dictionary_category_lang' => ['category_id', ['category_name']],
    ];

    /** Названия языков для промптов ИИ (с письменностью, где она важна) */
    public const AI_NAMES = [
        'kk' => 'Kazakh (Cyrillic script)',
        'ru' => 'Russian',
        'en' => 'English',
        'uz' => "Uzbek (Latin script, o'zbek lotin yozuvi)",
        'ky' => 'Kyrgyz (Cyrillic script)',
    ];

    public static function aiName(string $tag): string
    {
        return self::AI_NAMES[$tag] ?? $tag;
    }

    protected static $languages;

    /** Все языки (lang_id → строка languages) */
    public static function all(): array
    {
        if (self::$languages === null) {
            self::$languages = DB::table('languages')->orderBy('lang_id')->get()->keyBy('lang_id')->all();
        }

        return self::$languages;
    }

    public static function idByTag(string $tag): ?int
    {
        foreach (self::all() as $lang) {
            if ($lang->lang_tag === $tag) {
                return (int) $lang->lang_id;
            }
        }

        return null;
    }

    /** Языки перевода курса по порядку: [{lang_id, lang_tag, lang_name}] */
    public static function forCourse(?int $courseId): array
    {
        $rows = $courseId
            ? DB::table('course_languages')
                ->join('languages', 'languages.lang_id', '=', 'course_languages.lang_id')
                ->where('course_languages.course_id', $courseId)
                ->orderBy('course_languages.sort_num')
                ->get(['languages.lang_id', 'languages.lang_tag', 'languages.lang_name'])
                ->all()
            : [];

        if (!$rows) {
            // Курс без настройки (или ещё не создан) — как было: казахский и русский
            $rows = array_values(array_filter(self::all(), fn ($l) => in_array($l->lang_tag, self::defaultTags(), true)));
        }

        return array_map(fn ($l) => (object) ['lang_id' => (int) $l->lang_id, 'lang_tag' => $l->lang_tag, 'lang_name' => $l->lang_name], $rows);
    }

    public static function tagsForCourse(?int $courseId): array
    {
        return array_map(fn ($l) => $l->lang_tag, self::forCourse($courseId));
    }

    /** Языки нового курса по умолчанию (школы пока только в Казахстане) */
    public static function defaultTags(): array
    {
        return ['kk', 'ru'];
    }

    /** Сохранить языки курса (теги по порядку) */
    public static function setForCourse(int $courseId, array $tags): void
    {
        DB::table('course_languages')->where('course_id', $courseId)->delete();
        $sort = 0;
        foreach (array_values(array_unique($tags)) as $tag) {
            if ($id = self::idByTag($tag)) {
                DB::table('course_languages')->insert([
                    'course_id' => $courseId,
                    'lang_id' => $id,
                    'sort_num' => ++$sort,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Записать «настоящий» перевод (не запасной) одной записи на одном языке
     * $values — колонки таблицы, например ['word_translate' => '...']
     */
    public static function put(string $table, int $id, int $langId, array $values): void
    {
        [$fk] = self::TABLES[$table];
        $key = [$fk => $id, 'lang_id' => $langId];
        $exists = DB::table($table)->where($key)->exists();
        $values = array_merge($values, ['is_fallback' => 0, 'updated_at' => now()]);

        if ($exists) {
            DB::table($table)->where($key)->update($values);
        } else {
            DB::table($table)->insert(array_merge($key, $values, ['created_at' => now()]));
        }
    }

    /** Правила полей перевода: {prefix}{tag} для каждого языка курса */
    public static function rules(?int $courseId, string $prefix, string $rule): array
    {
        $rules = [];
        foreach (self::tagsForCourse($courseId) as $tag) {
            $rules[$prefix . $tag] = $rule;
        }

        return $rules;
    }

    /**
     * Сохранить переводы из формы ({prefix}{tag} на языках курса) в колонку $col
     * и обновить запасные строки. Старые переводы на языки, которых больше
     * нет в курсе, остаются (вернут язык — вернутся и они)
     */
    public static function saveFromRequest(string $table, int $id, ?int $courseId, $request, string $prefix, string $col, ?callable $clean = null): void
    {
        foreach (self::forCourse($courseId) as $lang) {
            $value = (string) $request->input($prefix . $lang->lang_tag, '');
            self::put($table, $id, $lang->lang_id, [$col => $clean ? $clean($value) : trim($value)]);
        }
        self::sync($table, $id, $courseId);
    }

    /** Переводы из массива tag → текст (ИИ, копирование) на языках курса */
    public static function saveMap(string $table, int $id, ?int $courseId, array $byTag, string $col): void
    {
        foreach (self::forCourse($courseId) as $lang) {
            if (isset($byTag[$lang->lang_tag]) && trim((string) $byTag[$lang->lang_tag]) !== '') {
                self::put($table, $id, $lang->lang_id, [$col => trim((string) $byTag[$lang->lang_tag])]);
            }
        }
        self::sync($table, $id, $courseId);
    }

    /** Настоящие переводы записи: lang_tag → строка таблицы */
    public static function real(string $table, int $id): array
    {
        [$fk] = self::TABLES[$table];
        $out = [];
        foreach (DB::table($table)->where($fk, $id)->where('is_fallback', 0)->get() as $row) {
            $tag = self::all()[$row->lang_id]->lang_tag ?? null;
            if ($tag) {
                $out[$tag] = $row;
            }
        }

        return $out;
    }

    /** Курс записи таблицы переводов */
    public static function courseIdFor(string $table, int $id): ?int
    {
        switch ($table) {
            case 'courses_lang':
                return $id;
            case 'course_levels_lang':
                return self::nullableInt(DB::table('course_levels')->where('level_id', $id)->value('course_id'));
            case 'dictionary_translate':
                return self::nullableInt(DB::table('dictionary')->where('word_id', $id)->value('course_id'));
            case 'sentences_translate':
                return self::nullableInt(DB::table('sentences')->where('sentence_id', $id)->value('course_id'));
            case 'tasks_lang':
                return self::nullableInt(self::lessonCourse(DB::table('tasks')->where('task_id', $id)->value('lesson_id')));
            case 'lesson_dictionary_category_lang':
                return self::nullableInt(self::lessonCourse(DB::table('lesson_dictionary_category')->where('category_id', $id)->value('lesson_id')));
        }

        return null;
    }

    /** Обновить запасные строки одной записи */
    public static function sync(string $table, int $id, ?int $courseId = null): void
    {
        $courseId = $courseId ?? self::courseIdFor($table, $id);
        self::syncIds($table, [$id], self::langIdsForCourse($courseId));
    }

    /** Обновить запасные строки всего содержимого курса (после смены языков курса) */
    public static function syncCourse(int $courseId): void
    {
        $langIds = self::langIdsForCourse($courseId);
        foreach (self::courseIds($courseId) as $table => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                self::syncIds($table, $chunk, $langIds);
            }
        }
    }

    /** Все курсы (миграция, команда content:fill-languages) */
    public static function syncAll(): void
    {
        foreach (DB::table('courses')->pluck('course_id') as $courseId) {
            self::syncCourse((int) $courseId);
        }
    }

    /** Сколько записей курса без настоящего перевода на язык (для «Перевести с ИИ») */
    public static function missingCount(int $courseId, int $langId): int
    {
        $count = 0;
        foreach (self::courseIds($courseId) as $table => $ids) {
            [$fk] = self::TABLES[$table];
            foreach (array_chunk($ids, 1000) as $chunk) {
                $have = DB::table($table)->whereIn($fk, $chunk)->where('lang_id', $langId)->where('is_fallback', 0)->distinct()->count($fk);
                $count += count($chunk) - $have;
            }
        }

        return $count;
    }

    /** Id записей курса по таблицам переводов */
    public static function courseIds(int $courseId): array
    {
        $levels = DB::table('course_levels')->where('course_id', $courseId)->pluck('level_id')->all();
        $lessons = DB::table('lessons')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->whereIn('course_sections.level_id', $levels ?: [0])
            ->pluck('lessons.lesson_id')->all();

        return [
            'courses_lang' => [$courseId],
            'course_levels_lang' => $levels,
            'tasks_lang' => $lessons ? DB::table('tasks')->whereIn('lesson_id', $lessons)->pluck('task_id')->all() : [],
            'dictionary_translate' => DB::table('dictionary')->where('course_id', $courseId)->pluck('word_id')->all(),
            'sentences_translate' => DB::table('sentences')->where('course_id', $courseId)->pluck('sentence_id')->all(),
            'lesson_dictionary_category_lang' => $lessons ? DB::table('lesson_dictionary_category')->whereIn('lesson_id', $lessons)->pluck('category_id')->all() : [],
        ];
    }

    /** Языки курса как lang_id, в порядке выбора источника: русский первым, если он в курсе */
    protected static function langIdsForCourse(?int $courseId): array
    {
        $ids = array_map(fn ($l) => $l->lang_id, self::forCourse($courseId));
        $ru = self::idByTag('ru');
        if ($ru && in_array($ru, $ids, true)) {
            $ids = array_merge([$ru], array_values(array_diff($ids, [$ru])));
        }

        return $ids;
    }

    protected static function syncIds(string $table, array $ids, array $sourceOrder): void
    {
        if (!$ids) {
            return;
        }
        [$fk, $cols] = self::TABLES[$table];
        $allLangIds = array_map('intval', array_keys(self::all()));
        $rows = DB::table($table)->whereIn($fk, $ids)->get()->groupBy($fk);
        $inserts = [];
        $now = now();

        foreach ($ids as $id) {
            $list = $rows->get($id, collect());
            $real = $list->where('is_fallback', 0)->keyBy('lang_id');
            if ($real->isEmpty()) {
                continue; // переводов ещё нет — нечего копировать
            }

            $source = null;
            foreach ($sourceOrder as $langId) {
                if ($real->has($langId)) {
                    $source = $real->get($langId);
                    break;
                }
            }
            $source = $source ?? $real->first();
            $values = [];
            foreach ($cols as $col) {
                $values[$col] = $source->$col ?? null;
            }

            $fallbacks = $list->where('is_fallback', 1)->groupBy('lang_id');
            foreach ($allLangIds as $langId) {
                if ($real->has($langId)) {
                    // Остались старые запасные строки рядом с настоящей — убрать
                    if ($fallbacks->has($langId)) {
                        DB::table($table)->where($fk, $id)->where('lang_id', $langId)->where('is_fallback', 1)->delete();
                    }
                    continue;
                }
                if ($fallbacks->has($langId)) {
                    $current = $fallbacks->get($langId)->first();
                    $same = true;
                    foreach ($cols as $col) {
                        if ((string) $current->$col !== (string) $values[$col]) {
                            $same = false;
                        }
                    }
                    if (!$same) {
                        DB::table($table)->where($fk, $id)->where('lang_id', $langId)->where('is_fallback', 1)
                            ->update(array_merge($values, ['updated_at' => $now]));
                    }
                    continue;
                }
                $inserts[] = array_merge([$fk => $id, 'lang_id' => $langId, 'is_fallback' => 1, 'created_at' => $now, 'updated_at' => $now], $values);
            }
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    public static function courseIdForLesson($lessonId): ?int
    {
        return self::nullableInt(self::lessonCourse($lessonId));
    }

    protected static function lessonCourse($lessonId)
    {
        if (!$lessonId) {
            return null;
        }

        return DB::table('lessons')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->where('lessons.lesson_id', $lessonId)
            ->value('course_levels.course_id');
    }

    protected static function nullableInt($v): ?int
    {
        return $v === null ? null : (int) $v;
    }
}
