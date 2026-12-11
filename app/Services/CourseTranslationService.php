<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Перевод содержимого курса на язык, добавленный в курс позже: названия
 * курса и уровней, заголовки заданий, категории словаря, переводы слов и
 * фраз. Переводятся только записи без настоящего перевода на этот язык.
 * Слова и фразы — с изучаемого языка (с русским / первым переводом как
 * подсказкой смысла), остальное — с русского / первого языка курса.
 * Ход — в кеше (status()), запуск — TranslateCourseContentJob
 */
class CourseTranslationService
{
    const BATCH = 60;

    public static function cacheKey(int $courseId, string $tag): string
    {
        return "course_translate:{$courseId}:{$tag}";
    }

    public static function status(int $courseId, string $tag): ?array
    {
        return Cache::get(self::cacheKey($courseId, $tag));
    }

    public static function setStatus(int $courseId, string $tag, array $status): void
    {
        Cache::put(self::cacheKey($courseId, $tag), $status, now()->addHours(2));
    }

    public function translate(int $courseId, string $tag): void
    {
        $langId = ContentLanguages::idByTag($tag);
        if (!$langId) {
            throw new \InvalidArgumentException("Unknown language {$tag}");
        }

        $courseLangs = array_map(fn ($l) => $l->lang_id, ContentLanguages::forCourse($courseId));
        $ru = ContentLanguages::idByTag('ru');
        // Источник: русский, если он есть в курсе, иначе первый язык курса (кроме переводимого)
        $sourceOrder = array_values(array_filter(
            array_merge(in_array($ru, $courseLangs, true) ? [$ru] : [], $courseLangs),
            fn ($id) => $id !== $langId
        ));
        $target = app(CourseLanguage::class)->forCourse($courseId);
        $targetName = $target['en'] ?? 'English';
        $toName = ContentLanguages::aiName($tag);

        // Что переводить: [table, id, col, source text, original (слово / фраза) или null]
        $items = [];
        foreach (ContentLanguages::courseIds($courseId) as $table => $ids) {
            [$fk, $cols] = ContentLanguages::TABLES[$table];
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = DB::table($table)->whereIn($fk, $chunk)->where('is_fallback', 0)->get()->groupBy($fk);
                $originals = $this->originals($table, $chunk);
                foreach ($chunk as $id) {
                    $real = $rows->get($id, collect())->keyBy('lang_id');
                    if ($real->has($langId)) {
                        continue;
                    }
                    $source = null;
                    foreach ($sourceOrder as $sid) {
                        if ($real->has($sid)) {
                            $source = $real->get($sid);
                            break;
                        }
                    }
                    $source = $source ?? $real->first();
                    if (!$source) {
                        continue;
                    }
                    foreach ($cols as $col) {
                        $text = trim((string) ($source->$col ?? ''));
                        // Пустые поля (описание, course_content) переносим как есть
                        $items[] = [$table, $id, $col, $text, $originals[$id] ?? null];
                    }
                }
            }
        }

        // Записи целиком: [table|id => [col => перевод]]
        $total = count($items);
        $done = 0;
        $results = [];
        self::setStatus($courseId, $tag, ['status' => 'running', 'done' => 0, 'total' => $total]);

        $toTranslate = array_values(array_filter($items, fn ($i) => $i[3] !== ''));
        foreach ($items as $i) {
            if ($i[3] === '') {
                $results["{$i[0]}|{$i[1]}"][$i[2]] = '';
                $done++;
            }
        }

        foreach (array_chunk($toTranslate, self::BATCH) as $batch) {
            $payload = [];
            foreach ($batch as $n => [$table, $id, $col, $text, $original]) {
                $entry = ['id' => (string) $n, 'text' => $text];
                if ($original !== null) {
                    // Слово / фраза курса: переводим оригинал, перевод — подсказка смысла
                    $entry = ['id' => (string) $n, 'original' => $original, 'meaning' => $text];
                }
                $payload[] = $entry;
            }

            $answer = $this->ask(
                "You translate content of a {$targetName} course for a language school into {$toName}.\n"
                . "Items with \"original\" are {$targetName} words or phrases from the course dictionary: translate the original into {$toName} "
                . "the way a learner dictionary does (\"meaning\" is an existing translation that shows the intended sense). "
                . "Give ONE most common translation, no alternatives or explanations, no final full stop; lowercase unless a proper name or a whole sentence.\n"
                . "Items with \"text\" are course titles, level names, task instructions or category names: translate the text into {$toName}, keep the tone and length.\n"
                . 'Return JSON: {"items": [{"id": "...", "translation": "..."}]}',
                json_encode($payload, JSON_UNESCAPED_UNICODE)
            );

            $byId = collect((array) ($answer['items'] ?? []))->keyBy('id');
            foreach ($batch as $n => [$table, $id, $col, $text]) {
                $translation = trim((string) ($byId->get((string) $n)['translation'] ?? ''));
                // Не перевелось — запись остаётся с запасной копией, повторный запуск её подхватит
                if ($translation !== '') {
                    $results["{$table}|{$id}"][$col] = $translation;
                }
            }

            $done += count($batch);
            self::setStatus($courseId, $tag, ['status' => 'running', 'done' => $done, 'total' => $total]);
        }

        // Сохраняем записи, у которых есть все текстовые поля (пустые — пустыми)
        foreach ($results as $key => $values) {
            [$table, $id] = explode('|', $key);
            [, $cols] = ContentLanguages::TABLES[$table];
            if (count(array_intersect(array_keys($values), $cols)) < count($cols)) {
                continue;
            }
            ContentLanguages::put($table, (int) $id, $langId, $values);
        }
        ContentLanguages::syncCourse($courseId);

        self::setStatus($courseId, $tag, ['status' => 'done', 'done' => $total, 'total' => $total]);
    }

    /** Оригиналы слов и фраз (изучаемый язык) для переводов словаря */
    protected function originals(string $table, array $ids): array
    {
        if ($table === 'dictionary_translate') {
            return DB::table('dictionary')->whereIn('word_id', $ids)->pluck('word', 'word_id')->all();
        }
        if ($table === 'sentences_translate') {
            return DB::table('sentences')->whereIn('sentence_id', $ids)->pluck('sentence', 'sentence_id')->all();
        }

        return [];
    }

    protected function ask(string $system, string $user): array
    {
        $response = Http::withToken(config('services.openai.key'))
            ->timeout(180)
            ->retry(3, 2000, fn ($e) => !($e instanceof \Illuminate\Http\Client\RequestException) || $e->response->serverError())
            ->post(rtrim(config('services.openai.url'), '/') . '/chat/completions', [
                'model' => config('services.openai.translate_model', 'gpt-4o'),
                'temperature' => 0.2,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
            ]);

        \App\Services\AiUsage::openaiChat($response, (string) config('services.openai.translate_model', 'gpt-4o'), 'course_translate');

        return json_decode($response->json('choices.0.message.content') ?? '{}', true) ?: [];
    }
}
