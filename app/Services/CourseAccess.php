<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Единое правило доступа к курсам.
 *
 * courses.school_id = NULL — курс платформы (EasySpeak), число — курс школы.
 *
 * Видеть:  суперадминистратор — всё; остальные — курсы платформы и курсы
 *          своей школы.
 * Менять:  курс школы — владелец школы и методист этой школы (и суперадмин);
 *          курс платформы — только суперадминистратор.
 *
 * Курс по любому параметру маршрута (task_id, lesson_id, section_id, …)
 * находит resolveCourseId(); middleware course_access проверяет доступ.
 */
class CourseAccess
{
    const EDITOR_ROLES = ['school_owner', 'methodist'];

    // Видят черновики курсов своей школы
    const DRAFT_VIEWER_ROLES = ['school_owner', 'school_admin', 'mentor', 'methodist'];

    /** school_id => скрыла ли школа курсы EasySpeak (на время жизни объекта) */
    protected $hidesPlatformCache = [];

    public function isSuperAdmin(?User $user): bool
    {
        return $user !== null && $user->hasRole('super_admin');
    }

    /** Курс (school_id) — или null, если курса нет */
    public function findCourse($courseId): ?object
    {
        if (!$courseId) {
            return null;
        }
        return DB::table('courses')->where('course_id', $courseId)->first(['course_id', 'school_id', 'is_published']);
    }

    /**
     * $forResources — проверка ради слов / фраз курса (образовательная программа):
     * курсы EasySpeak, скрытые школой, остаются источником ресурсов
     */
    public function canView(?User $user, ?object $course, bool $forResources = false): bool
    {
        if (!$course) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        if ($course->school_id !== null
            && ($user === null || (int) $course->school_id !== (int) $user->school_id)) {
            return false;
        }
        if ($course->school_id === null && !$forResources && $this->schoolHidesPlatform($user)) {
            return false;
        }

        // Черновик: сотрудники школы курса и ученики её групп на этом курсе
        // (иначе сорвался бы уже назначенный урок)
        if (!property_exists($course, 'is_published') && isset($course->course_id)) {
            $course = $this->findCourse($course->course_id) ?? $course;
        }
        if ((int) ($course->is_published ?? 1) === 1) {
            return true;
        }
        if ($user === null || $course->school_id === null) {
            return false;
        }
        return $user->hasRole(self::DRAFT_VIEWER_ROLES)
            || $this->isGroupMember($user, $course->course_id);
    }

    /** Школа пользователя скрыла курсы EasySpeak (суперадмину — никогда) */
    public function schoolHidesPlatform(?User $user): bool
    {
        if ($user === null || !$user->school_id || $this->isSuperAdmin($user)) {
            return false;
        }
        if (!array_key_exists($user->school_id, $this->hidesPlatformCache)) {
            $this->hidesPlatformCache[$user->school_id] = (bool) DB::table('schools')
                ->where('school_id', $user->school_id)
                ->value('hide_platform_courses');
        }
        return $this->hidesPlatformCache[$user->school_id];
    }

    /** Ученик состоит в активной группе на уровне курса */
    public function isGroupMember(User $user, $courseId): bool
    {
        return DB::table('group_members')
            ->join('groups', 'groups.group_id', '=', 'group_members.group_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'groups.level_id')
            ->where('group_members.member_id', $user->user_id)
            ->where('group_members.status_type_id', 1)
            ->where('course_levels.course_id', $courseId)
            ->exists();
    }

    public function canEdit(?User $user, ?object $course): bool
    {
        if (!$course || $user === null) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        if ($course->school_id === null) {
            return false;
        }
        return (int) $course->school_id === (int) $user->school_id
            && $user->hasRole(self::EDITOR_ROLES);
    }

    /**
     * Ограничить запрос курсами, которые видит пользователь.
     * $column — колонка courses.school_id в запросе (с алиасом таблицы)
     */
    public function scopeVisible($query, ?User $user, string $column = 'courses.school_id', bool $forResources = false)
    {
        if ($this->isSuperAdmin($user)) {
            return $query;
        }

        $table = explode('.', $column)[0];
        $published = $table . '.is_published';
        $courseId = $table . '.course_id';
        // Школа скрыла курсы EasySpeak — их нет в списках (кроме слов / фраз)
        $platformHidden = !$forResources && $this->schoolHidesPlatform($user);

        return $query->where(function ($q) use ($user, $column, $published, $courseId, $platformHidden) {
            // Курсы платформы — только опубликованные (черновики платформы видит суперадмин)
            $q->where(function ($p) use ($column, $published, $platformHidden) {
                $p->whereNull($column)->where($published, 1);
                if ($platformHidden) {
                    $p->whereRaw('1 = 0');
                }
            });
            if ($user === null) {
                return;
            }
            $q->orWhere(function ($own) use ($user, $column, $published, $courseId) {
                $own->where($column, $user->school_id);
                // Черновик своей школы: сотрудникам — всегда, ученику — если он в группе курса
                if (!$user->hasRole(self::DRAFT_VIEWER_ROLES)) {
                    $own->where(function ($d) use ($user, $published, $courseId) {
                        $d->where($published, 1)->orWhereExists(function ($g) use ($user, $courseId) {
                            $g->select(DB::raw(1))
                                ->from('group_members')
                                ->join('groups', 'groups.group_id', '=', 'group_members.group_id')
                                ->join('course_levels as draft_levels', 'draft_levels.level_id', '=', 'groups.level_id')
                                ->where('group_members.member_id', $user->user_id)
                                ->where('group_members.status_type_id', 1)
                                ->whereColumn('draft_levels.course_id', $courseId);
                        });
                    });
                }
            });
        });
    }

    // ===== Файлы =====
    // files.school_id = NULL — файл платформы (загрузил суперадмин), число — школы.
    // Библиотека: суперадмин — файлы платформы; школа — файлы платформы (только
    // выбрать) и свои. Правка файла — только своего (суперадмин — платформы)

    public function scopeOwnFiles($query, ?User $user, string $column = 'files.school_id')
    {
        if ($this->isSuperAdmin($user)) {
            return $query->whereNull($column);
        }
        return $query->where($column, $user ? $user->school_id : 0);
    }

    /** Файлы, которые пользователь видит в библиотеке и может выбрать */
    public function scopeLibraryFiles($query, ?User $user, string $column = 'files.school_id')
    {
        if ($this->isSuperAdmin($user)) {
            return $query->whereNull($column);
        }
        return $query->where(function ($q) use ($user, $column) {
            $q->whereNull($column);
            if ($user !== null) {
                $q->orWhere($column, $user->school_id);
            }
        });
    }

    /**
     * Ссылки из запроса на файлы, слова и фразы допустимы для курса:
     * ресурс платформы или школы этого курса. Курсу платформы — только
     * ресурсы платформы (иначе удаление школы сломало бы контент платформы).
     * Несуществующие id пропускаем — их отклонит сама проверка запроса
     */
    public function requestRefsAllowed($request, object $course): bool
    {
        $school = $course->school_id;

        $fileIds = [];
        foreach ($request->all() as $key => $value) {
            if (!is_string($key) || !preg_match('/(^|_)file_id$|file_from_library/', $key)) {
                continue;
            }
            foreach ((array) $value as $id) {
                if (is_numeric($id)) {
                    $fileIds[] = (int) $id;
                }
            }
        }

        $wordIds = $this->jsonIds($request->input('words'), 'word_id');
        $sentenceIds = $this->jsonIds($request->input('sentences'), 'sentence_id');

        $foreign = function ($query, string $column) use ($school) {
            $query->whereNotNull($column);
            if ($school !== null) {
                $query->where($column, '!=', $school);
            }
            return $query->exists();
        };

        if ($fileIds && $foreign(DB::table('files')->whereIn('file_id', $fileIds), 'files.school_id')) {
            return false;
        }
        if ($wordIds && $foreign(
            DB::table('dictionary')->join('courses', 'courses.course_id', '=', 'dictionary.course_id')
                ->whereIn('dictionary.word_id', $wordIds),
            'courses.school_id'
        )) {
            return false;
        }
        if ($sentenceIds && $foreign(
            DB::table('sentences')->join('courses', 'courses.course_id', '=', 'sentences.course_id')
                ->whereIn('sentences.sentence_id', $sentenceIds),
            'courses.school_id'
        )) {
            return false;
        }

        return true;
    }

    /** id из JSON-массива объектов (поле words / sentences в запросе) */
    protected function jsonIds($json, string $field): array
    {
        $items = is_string($json) ? json_decode($json) : $json;
        if (!is_array($items)) {
            return [];
        }
        $ids = [];
        foreach ($items as $item) {
            $id = is_object($item) ? ($item->$field ?? null) : (is_array($item) ? ($item[$field] ?? null) : null);
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        return $ids;
    }

    public function canEditFile(?User $user, $file): bool
    {
        if (!$file || $user === null) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return $file->school_id === null;
        }
        return $file->school_id !== null && (int) $file->school_id === (int) $user->school_id;
    }

    // ===== Курс по сущности =====

    public function courseIdBySlug($slug)
    {
        return DB::table('courses')->where('course_name_slug', $slug)->value('course_id');
    }

    public function courseIdByLevel($levelId)
    {
        return DB::table('course_levels')->where('level_id', $levelId)->value('course_id');
    }

    public function courseIdBySection($sectionId)
    {
        return DB::table('course_sections')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->where('course_sections.section_id', $sectionId)
            ->value('course_levels.course_id');
    }

    public function courseIdByLesson($lessonId)
    {
        return DB::table('lessons')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->where('lessons.lesson_id', $lessonId)
            ->value('course_levels.course_id');
    }

    public function courseIdByTask($taskId)
    {
        $lessonId = DB::table('tasks')->where('task_id', $taskId)->value('lesson_id');
        return $lessonId ? $this->courseIdByLesson($lessonId) : null;
    }

    public function courseIdByMaterial($materialId)
    {
        $lessonId = DB::table('lesson_materials')->where('lesson_material_id', $materialId)->value('lesson_id');
        return $lessonId ? $this->courseIdByLesson($lessonId) : null;
    }

    public function courseIdByWord($wordId)
    {
        return DB::table('dictionary')->where('word_id', $wordId)->value('course_id');
    }

    public function courseIdBySentence($sentenceId)
    {
        return DB::table('sentences')->where('sentence_id', $sentenceId)->value('course_id');
    }

    /**
     * Курсы, на которые указывают параметры маршрута / запроса.
     * Каждый найденный параметр даёт свой course_id; null — сущность не найдена.
     */
    public function resolveCourseIds(array $params): array
    {
        $map = [
            'task_id' => 'courseIdByTask',
            'lesson_material_id' => 'courseIdByMaterial',
            'lesson_id' => 'courseIdByLesson',
            'section_id' => 'courseIdBySection',
            'level_id' => 'courseIdByLevel',
            'word_id' => 'courseIdByWord',
            'sentence_id' => 'courseIdBySentence',
            'course_slug' => 'courseIdBySlug',
        ];

        $ids = [];
        foreach ($map as $param => $method) {
            if (array_key_exists($param, $params) && $params[$param] !== null && $params[$param] !== '') {
                $ids[$param] = $this->{$method}($params[$param]);
            }
        }
        if (isset($params['course_id']) && $params['course_id'] !== '') {
            $ids['course_id'] = DB::table('courses')->where('course_id', $params['course_id'])->value('course_id');
        }
        return $ids;
    }
}
