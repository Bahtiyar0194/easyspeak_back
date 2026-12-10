<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Копия урока или задания в другой курс (этап 6).
 *
 * Копируется структура: урок, его материалы, задания со всеми настройками и
 * словарь урока. Слова, фразы и файлы не дублируются — копия ссылается на те
 * же записи (ресурсы EasySpeak школа использует, но не меняет). Текстовые
 * блоки (blocks) копируются: это содержимое конкретного материала.
 *
 * Не копируются результаты учеников, конференции, чаты с ИИ.
 * Вызывать внутри транзакции (copyLesson / copyTask сами её не открывают).
 */
class ContentCopyService
{
    /** Скопировать урок в конец раздела; вернуть id нового урока */
    public function copyLesson($lessonId, $targetSectionId, $operatorId): int
    {
        $lesson = DB::table('lessons')->where('lesson_id', $lessonId)->first();

        $newLessonId = $this->copyRow('lessons', 'lesson_id', $lesson, [
            'section_id' => $targetSectionId,
            // Урок теста на уровень привязан к тесту EasySpeak — в копии это обычный урок
            'quiz_level_id' => null,
            'sort_num' => $this->nextSort('lessons', 'section_id', $targetSectionId),
        ]);

        // Материалы урока
        $materials = DB::table('lesson_materials')->where('lesson_id', $lessonId)->orderBy('sort_num')->get();
        foreach ($materials as $material) {
            $this->copyRow('lesson_materials', 'lesson_material_id', $material, [
                'lesson_id' => $newLessonId,
                'block_id' => $this->copyBlock($material->block_id),
            ]);
        }

        // Задания — в том же порядке
        $tasks = DB::table('tasks')->where('lesson_id', $lessonId)->orderBy('sort_num')->orderBy('task_id')->get();
        foreach ($tasks as $task) {
            $this->copyTaskRow($task, $newLessonId, $operatorId, $task->sort_num);
        }

        // Словарь урока: категории, их названия и слова (слова — те же записи словаря)
        $categories = DB::table('lesson_dictionary_category')->where('lesson_id', $lessonId)->orderBy('sort_num')->get();
        foreach ($categories as $category) {
            $newCategoryId = $this->copyRow('lesson_dictionary_category', 'category_id', $category, [
                'lesson_id' => $newLessonId,
                'operator_id' => $operatorId,
            ]);
            $this->copyChildren('lesson_dictionary_category_lang', 'id', 'category_id', $category->category_id, $newCategoryId);
            // У курса-получателя могут быть другие языки — пересчитать запасные переводы
            ContentLanguages::sync('lesson_dictionary_category_lang', $newCategoryId);
            $this->copyChildren('lesson_dictionary', 'lesson_dictionary_id', 'category_id', $category->category_id, $newCategoryId);
        }

        return $newLessonId;
    }

    /** Скопировать задание в конец урока; вернуть id нового задания */
    public function copyTask($taskId, $targetLessonId, $operatorId): int
    {
        $task = DB::table('tasks')->where('task_id', $taskId)->first();

        return $this->copyTaskRow($task, $targetLessonId, $operatorId, $this->nextSort('tasks', 'lesson_id', $targetLessonId));
    }

    protected function copyTaskRow(object $task, $targetLessonId, $operatorId, $sortNum): int
    {
        $old = $task->task_id;

        $new = $this->copyRow('tasks', 'task_id', $task, [
            'lesson_id' => $targetLessonId,
            'operator_id' => $operatorId,
            'sort_num' => $sortNum,
        ]);

        // Простые дочерние записи задания
        $this->copyChildren('tasks_lang', 'id', 'task_id', $old, $new);
        ContentLanguages::sync('tasks_lang', $new);
        $this->copyChildren('task_options', 'task_option_id', 'task_id', $old, $new);
        $this->copyChildren('task_questions', 'task_question_id', 'task_id', $old, $new);

        // Материалы задания (текстовый блок — своя копия)
        foreach (DB::table('task_materials')->where('task_id', $old)->get() as $material) {
            $this->copyRow('task_materials', 'task_material_id', $material, [
                'task_id' => $new,
                'block_id' => $this->copyBlock($material->block_id),
            ]);
        }

        // Слова задания и то, что на них ссылается (пропущенные буквы, слоги)
        foreach (DB::table('task_words')->where('task_id', $old)->orderBy('task_word_id')->get() as $word) {
            $newWord = $this->copyRow('task_words', 'task_word_id', $word, ['task_id' => $new]);
            $this->copyChildren('missing_letters', 'missing_letter_id', 'task_word_id', $word->task_word_id, $newWord);
            $this->copyChildren('word_syllables', 'word_syllable_id', 'task_word_id', $word->task_word_id, $newWord);
        }

        // Фразы задания: пропущенные слова и материалы к фразе
        foreach (DB::table('task_sentences')->where('task_id', $old)->orderBy('task_sentence_id')->get() as $sentence) {
            $newSentence = $this->copyRow('task_sentences', 'task_sentence_id', $sentence, ['task_id' => $new]);
            $this->copyChildren('missing_words', 'missing_word_id', 'task_sentence_id', $sentence->task_sentence_id, $newSentence);
            foreach (DB::table('task_sentence_materials')->where('task_sentence_id', $sentence->task_sentence_id)->get() as $material) {
                $this->copyRow('task_sentence_materials', 'task_sentence_material_id', $material, [
                    'task_sentence_id' => $newSentence,
                    'block_id' => $this->copyBlock($material->block_id),
                ]);
            }
        }

        // Вопросы с вариантами ответов
        foreach (DB::table('phrase_questions')->where('task_id', $old)->orderBy('question_id')->get() as $question) {
            $newQuestion = $this->copyRow('phrase_questions', 'question_id', $question, ['task_id' => $new]);
            $this->copyChildren('phrase_answers', 'answer_id', 'question_id', $question->question_id, $newQuestion);
        }

        // Разделы слов (распределение по группам)
        foreach (DB::table('word_sections')->where('task_id', $old)->orderBy('word_section_id')->get() as $section) {
            $newSection = $this->copyRow('word_sections', 'word_section_id', $section, ['task_id' => $new]);
            $this->copyChildren('word_section_items', 'word_section_item_id', 'word_section_id', $section->word_section_id, $newSection);
        }

        return $new;
    }

    // ===== Вспомогательное =====

    /** Копия строки без первичного ключа, с заменами и новыми датами */
    protected function copyRow(string $table, string $pk, object $row, array $overrides = []): int
    {
        $data = (array) $row;
        unset($data[$pk]);
        $data = array_merge($data, $overrides);
        $now = now();
        if (array_key_exists('created_at', $data)) {
            $data['created_at'] = $now;
        }
        if (array_key_exists('updated_at', $data)) {
            $data['updated_at'] = $now;
        }
        return (int) DB::table($table)->insertGetId($data, $pk);
    }

    /** Скопировать все строки таблицы по родителю, заменив ссылку на нового родителя */
    protected function copyChildren(string $table, string $pk, string $fk, $oldParent, $newParent): void
    {
        foreach (DB::table($table)->where($fk, $oldParent)->orderBy($pk)->get() as $row) {
            $this->copyRow($table, $pk, $row, [$fk => $newParent]);
        }
    }

    protected function copyBlock($blockId)
    {
        if (!$blockId) {
            return $blockId;
        }
        $block = DB::table('blocks')->where('block_id', $blockId)->first();
        return $block ? $this->copyRow('blocks', 'block_id', $block) : null;
    }

    protected function nextSort(string $table, string $column, $value): int
    {
        return (int) DB::table($table)->where($column, $value)->max('sort_num') + 1;
    }
}
