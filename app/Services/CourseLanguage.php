<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Изучаемый язык курса (courses.target_lang, справочник config/course_languages.php).
 *
 * Нужен подсказкам ИИ, переводу, транскрипции, озвучке и распознаванию речи,
 * а также чтобы не создавать задания, которые для языка не работают
 * (деление фразы по пробелам, буквы слова, ударный слог)
 */
class CourseLanguage
{
    const DEFAULT = 'en';

    /** Задания, которым нужны слова, разделённые пробелами */
    const NEEDS_SPACES = ['form_a_sentence_out_of_the_words', 'fill_in_the_blanks_in_the_sentence', 'pronunciation_check'];
    /** Задания на отдельные буквы слова */
    const NEEDS_LETTERS = ['form_a_word_out_of_the_letters', 'insert_the_missing_letters_in_the_word'];
    /** Задание на ударный слог */
    const NEEDS_STRESS = ['find_the_stressed_syllable'];

    /** Описание языка по коду (неизвестный код — английский) */
    public function get(?string $code): array
    {
        $all = config('course_languages');
        $code = isset($all[$code]) ? $code : self::DEFAULT;
        return array_merge(['code' => $code], $all[$code]);
    }

    public function codeOfCourse($courseId): string
    {
        $code = $courseId ? DB::table('courses')->where('course_id', $courseId)->value('target_lang') : null;
        return $this->get($code)['code'];
    }

    public function forCourse($courseId): array
    {
        return $this->get($this->codeOfCourse($courseId));
    }

    public function forLesson($lessonId): array
    {
        return $this->forCourse(app(CourseAccess::class)->courseIdByLesson($lessonId));
    }

    public function forTask($taskId): array
    {
        return $this->forCourse(app(CourseAccess::class)->courseIdByTask($taskId));
    }

    public function forMaterial($lessonMaterialId): array
    {
        return $this->forCourse(app(CourseAccess::class)->courseIdByMaterial($lessonMaterialId));
    }

    /** Типы заданий, которые для языка не работают */
    public function unsupportedTaskTypes(array $language): array
    {
        $out = [];
        if (!$language['spaced'] || $language['rtl']) {
            $out = array_merge($out, self::NEEDS_SPACES);
        }
        if (!$language['alphabetic']) {
            $out = array_merge($out, self::NEEDS_LETTERS);
        }
        if (!$language['stress']) {
            $out = array_merge($out, self::NEEDS_STRESS);
        }
        return array_values(array_unique($out));
    }

    public function taskTypeSupported(string $taskTypeSlug, array $language): bool
    {
        return !in_array($taskTypeSlug, $this->unsupportedTaskTypes($language), true);
    }
}
