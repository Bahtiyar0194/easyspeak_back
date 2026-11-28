<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * История чата с ИИ порциями, как в мессенджерах: последние N сообщений,
 * а при прокрутке вверх — более ранние (?before={uuid}&limit=N).
 *
 * Отдаёт ['messages' => [...по возрастанию...], 'has_more' => bool]
 */
class ChatHistory
{
    const DEFAULT_LIMIT = 20;
    const MAX_LIMIT = 50;

    /**
     * $query — выборка сообщений одного пользователя (без сортировки),
     * $table — таблица чата (material_explains_chat / speaking_explains_chat)
     */
    public function page($query, string $table, Request $request): array
    {
        $limit = (int) $request->input('limit', self::DEFAULT_LIMIT);
        $limit = max(1, min(self::MAX_LIMIT, $limit ?: self::DEFAULT_LIMIT));

        // Курсор — uuid самого раннего уже показанного сообщения
        if ($request->filled('before')) {
            // select() заменяет колонки выборки (first([...]) при заданном select их
            // игнорирует, а value('таблица.id') ищет атрибут с точкой в имени)
            $cursor = (clone $query)
                ->where("$table.uuid", $request->input('before'))
                ->select("$table.id as cursor_id")
                ->first();
            $beforeId = $cursor->cursor_id ?? null;
            if (!$beforeId) {
                return ['messages' => [], 'has_more' => false];
            }
            $query->where("$table.id", '<', $beforeId);
        }

        $rows = $query->orderByDesc("$table.id")->take($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return [
            'messages' => $rows->take($limit)->reverse()->values(),
            'has_more' => $hasMore,
        ];
    }
}
