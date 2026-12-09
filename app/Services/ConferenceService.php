<?php
namespace App\Services;
use App\Models\Language;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\Conference;
use App\Models\B2cConference;
use App\Models\B2cConferenceLevel;
use App\Models\B2cConferenceMember;
use App\Models\Group;
use App\Models\GroupMember;
use Str;
use Carbon\Carbon;
use DB;

use App\Services\CourseService;
use App\Services\SchoolService;

class ConferenceService
{
    protected $courseService;
    protected $schoolService;

    public function __construct(CourseService $courseService, SchoolService $schoolService)
    {
        $this->courseService = $courseService;
        $this->schoolService = $schoolService;
    }

    public function createConference($group_id, $lesson_id, $forced, $start_time, $end_time){

        $group = Group::findOrFail($group_id);

        $conference = new Conference();
        $conference->uuid = str_replace('-', '', (string) Str::uuid());
        $conference->group_id = $group_id;
        $conference->lesson_id = $lesson_id;
        $conference->forced = $forced;
        $conference->operator_id = auth()->user()->user_id;
        $conference->mentor_id = $group->mentor_id;
        $conference->start_time = $start_time;
        $conference->end_time = $end_time;
        $conference->save();

        return $conference;
    }

    // $start_lesson_id — урок, с которого начинается расписание (null — с первого)
    public function createConferences($group_id, $level_id, $start_time, $selected_days, $all_lessons_is_conference, $start_lesson_id = null){
        $schedule = $this->generateScheduleDates(
            $level_id,
            $start_time,
            $selected_days,
            $all_lessons_is_conference,
            $this->courseService->levelLessonIdsFrom($level_id, $start_lesson_id)
        );

        foreach ($schedule as $item) {
            $this->createConference(
                $group_id,
                $item['lesson_id'],
                false,
                $item['start_time'],
                $item['end_time']
            );
        }
    }

    public function editConferences(
        $group_id, 
        $level_id, 
        $start_time, 
        $selected_days, 
        $all_lessons_is_conference,
        $schedule_option,
        $start_lesson_id = null
    ) {
        DB::transaction(function () use (
            $group_id,
            $level_id,
            $start_time,
            $selected_days,
            $all_lessons_is_conference,
            $schedule_option,
            $start_lesson_id
        ) {
            $group = Group::findOrFail($group_id);
            $operatorId = auth()->user()->user_id;
            $now = Carbon::now();

            // Уроки уровня по порядку, начиная со стартового урока группы
            $programLessonIds = $this->courseService->levelLessonIdsFrom($level_id, $start_lesson_id);

            if ($schedule_option === 'only_future') {
                // === РЕЖИМ 1: Изменения только для будущих уроков ===

                // 1. Крайний пройденный урок — по порядку уроков уровня (тот же
                //    порядок, что у расписания: sort_num раздела, затем урока).
                //    Раньше разделы сравнивались по section_id: если разделы
                //    переставляли, пересчёт мог выбросить или повторить уроки
                $passedLessonIds = Conference::where('group_id', $group_id)
                    ->where('start_time', '<=', $now->format('Y-m-d H:i:s'))
                    ->pluck('lesson_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $sequence = $this->courseService->levelLessonSequence($level_id)
                    ->pluck('lesson_id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();

                $lastIndex = -1;
                foreach ($sequence as $index => $lessonId) {
                    if (in_array($lessonId, $passedLessonIds, true)) {
                        $lastIndex = $index;
                    }
                }

                // 2–3. Уроки после последнего пройденного и не раньше стартового.
                //      Фильтр по типу урока (только с учителем) — в generateScheduleDates
                $futureLessonIds = array_values(array_intersect(
                    array_slice($sequence, $lastIndex + 1),
                    $programLessonIds
                ));

                // Если будущих уроков не осталось — завершаем
                if (empty($futureLessonIds)) {
                    return;
                }

                // 4. Точка отсчета для предстоящих уроков
                $newStartDate = Carbon::parse($start_time)->isPast() ? $now->format('Y-m-d H:i:s') : $start_time;

                // 5. Генерируем даты только для оставшихся уроков
                $schedule = $this->generateScheduleDates(
                    $level_id, 
                    $newStartDate, 
                    $selected_days, 
                    $all_lessons_is_conference, 
                    $futureLessonIds
                );

                // 6. Удаляем только нефиксированные будущие конференции
                Conference::where('group_id', $group_id)
                    ->where('forced', 0)
                    ->where('start_time', '>', $now->format('Y-m-d H:i:s'))
                    ->delete();

            } else {
                // === РЕЖИМ 2: Полный пересчет всего расписания с самого начала ===

                $schedule = $this->generateScheduleDates(
                    $level_id,
                    $start_time,
                    $selected_days,
                    $all_lessons_is_conference,
                    $programLessonIds
                );

                $newLessonIds = array_column($schedule, 'lesson_id');

                Conference::where('group_id', $group_id)
                    ->where('forced', 0)
                    ->whereNotIn('lesson_id', $newLessonIds)
                    ->delete();
            }

            // 7. Записываем / обновляем новые даты в базе
            foreach ($schedule as $item) {
                $conference = Conference::where('group_id', $group_id)
                    ->where('lesson_id', $item['lesson_id'])
                    ->where('forced', 0)
                    ->first();

                if ($conference) {
                    $conference->update([
                        'operator_id' => $operatorId,
                        'mentor_id'   => $group->mentor_id,
                        'start_time'  => $item['start_time'],
                        'end_time'    => $item['end_time'],
                    ]);
                } else {
                    Conference::create([
                        'uuid'        => str_replace('-', '', (string) Str::uuid()),
                        'group_id'    => $group_id,
                        'lesson_id'   => $item['lesson_id'],
                        'forced'      => 0,
                        'operator_id' => $operatorId,
                        'mentor_id'   => $group->mentor_id,
                        'start_time'  => $item['start_time'],
                        'end_time'    => $item['end_time'],
                    ]);
                }
            }
        });
    }

    /**
     * Какие конференции школы видит пользователь (B2B). Запрос должен содержать
     * join'ы mentor (users) и group_members — как в getCurrentConferences.
     */
    protected function applyConferenceAccess($query, $auth_user): void
    {
        $isOwner = $auth_user->hasRole(['super_admin', 'school_owner', 'school_admin']);
        $isMentor = $auth_user->hasRole(['mentor']);
        $isLearner = $auth_user->hasRole(['learner']);

        if ($isOwner || $isMentor || $isLearner) {
            $query->where(function ($query) use ($isOwner, $isMentor, $isLearner, $auth_user) {
                if ($isOwner) {
                    $query->orWhere('mentor.school_id', '=', $auth_user->school_id);
                }
                if ($isMentor || $isLearner) {
                    $query->orWhere('conferences.mentor_id', '=', $auth_user->user_id)
                    ->orWhere('group_members.member_id', '=', $auth_user->user_id)
                    ->where('group_members.status_type_id', '=', 1);
                }
            });
        }
    }

    /**
     * Лёгкий статус для опроса с клиента (меню, дашборд, страница конференций).
     * Те же условия доступа и то же окно, что у getCurrentConferences
     * (за N минут до начала — до конца), но без загрузки участников и т.п.
     *
     * live    — идёт ли прямо сейчас (start_time <= now <= end_time) хотя бы одна;
     * current — ключи «текущих» конференций (uuid|start_time). Клиент сравнивает
     *           их с прошлым ответом и перезагружает список, только если они изменились.
     */
    public function getLiveStatus($request): array
    {
        $auth_user = auth()->user();
        $now = now();
        $openFrom = Carbon::now()->addMinutes(config('app.conference_before_minutes'));

        if(!$this->schoolService->isAiSchoolDomain($auth_user->school_id)){
            $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

            $query = Conference::leftJoin('groups', 'conferences.group_id', '=', 'groups.group_id')
            ->leftJoin('group_members', 'groups.group_id', '=', 'group_members.group_id')
            ->leftJoin('users as mentor', 'conferences.mentor_id', '=', 'mentor.user_id')
            ->leftJoin('course_levels', 'groups.level_id', '=', 'course_levels.level_id')
            ->leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->leftJoin('courses', 'course_levels.course_id', '=', 'courses.course_id')
            ->leftJoin('courses_lang', 'courses.course_id', '=', 'courses_lang.course_id')
            // Как в списке текущих: конференция без перевода курса в нём не показывается
            ->where('courses_lang.lang_id', '=', optional($language)->lang_id)
            ->where('course_levels_lang.lang_id', '=', optional($language)->lang_id)
            ->where('conferences.start_time', '<=', $openFrom)
            ->where('conferences.end_time', '>=', $now)
            ->select('conferences.uuid', 'conferences.start_time')
            ->distinct();

            $this->applyConferenceAccess($query, $auth_user);
        }
        else{
            $query = B2cConference::leftJoin('b2c_conference_members', 'b2c_conferences.conference_id', '=', 'b2c_conference_members.conference_id')
            ->where('b2c_conferences.start_time', '<=', $openFrom)
            ->where('b2c_conferences.end_time', '>=', $now)
            ->select('b2c_conferences.uuid', 'b2c_conferences.start_time')
            ->distinct();

            if($auth_user->hasOnlyRoles(['learner'])){
                $query->where(function($query) use($auth_user) {
                    $query->where('b2c_conference_members.member_id', '=', $auth_user->user_id)
                    ->orWhere('b2c_conferences.is_free', '=' , 1);
                });
            }
        }

        $conferences = $query->get();

        return [
            'live' => $conferences->contains(function ($conference) use ($now) {
                return Carbon::parse($conference->start_time)->lte($now);
            }),
            'current' => $conferences->map(function ($conference) {
                return $conference->uuid . '|' . $conference->start_time;
            })->sort()->values()->all(),
        ];
    }

    public function getCurrentConferences($request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        // Получаем текущего аутентифицированного пользователя
        $auth_user = auth()->user();

        $isOnlyLearner = $auth_user->hasOnlyRoles(['learner']);

        if(!$this->schoolService->isAiSchoolDomain($auth_user->school_id)){
            $current_conferences = Conference::leftJoin('groups', 'conferences.group_id', '=', 'groups.group_id')
            ->leftJoin('group_members', 'groups.group_id', '=', 'group_members.group_id')
            ->leftJoin('users as mentor', 'conferences.mentor_id', '=', 'mentor.user_id')
            ->leftJoin('course_levels', 'groups.level_id', '=', 'course_levels.level_id')
            ->leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->leftJoin('courses', 'course_levels.course_id', '=', 'courses.course_id')
            ->leftJoin('courses_lang', 'courses.course_id', '=', 'courses_lang.course_id')
            ->leftJoin('lessons', 'conferences.lesson_id', '=', 'lessons.lesson_id')
            ->select(
                'conferences.uuid',
                'conferences.lesson_id',
                'conferences.operator_id',
                'conferences.created_at',
                'conferences.start_time',
                'conferences.end_time',
                'conferences.forced',
                'lessons.lesson_name',
                'mentor.first_name as mentor_first_name',
                'mentor.last_name as mentor_last_name',
                'courses_lang.course_name',
                'course_levels_lang.level_name',
                'groups.group_name',
                'groups.group_id'
            )
            ->where('courses_lang.lang_id', '=', $language->lang_id)
            ->where('course_levels_lang.lang_id', '=', $language->lang_id)
            // Доступ за 10 минут до начала
            ->where('conferences.start_time', '<=', Carbon::now()->addMinutes(config('app.conference_before_minutes')))
            ->where('conferences.end_time', '>=', now())
            ->distinct();

            $this->applyConferenceAccess($current_conferences, $auth_user);

            $current_conferences = $current_conferences->get()->map(function ($conference) use($isOnlyLearner, $auth_user) {

                if($isOnlyLearner === true){
                    $conference->is_bought_status = $this->courseService->lessonIsBoughtStatus($conference->lesson_id, $auth_user->user_id);
                }

                $conference->created_at_formatted = Carbon::parse($conference->created_at)
                    ->translatedFormat('H:i');
            
                $conference->start_time_formatted = Carbon::parse($conference->start_time)
                    ->translatedFormat('H:i');
            
                $conference->end_time_formatted = Carbon::parse($conference->end_time)
                    ->translatedFormat('H:i');

                $members = GroupMember::where('group_members.group_id', '=', $conference->group_id)
                ->where('group_members.status_type_id', '=', 1)
                ->leftJoin('users', 'group_members.member_id', '=', 'users.user_id')
                ->select(
                    'users.user_id',
                    'users.last_name',
                    'users.first_name',
                    'users.avatar'
                )
                ->get();

                $conference->members = $members;
            
                return $conference;
            });
        }
        else{
            $current_conferences = B2cConference::leftJoin('users as moderator', 'b2c_conferences.mentor_id', '=', 'moderator.user_id')
            ->leftJoin('users as operator', 'b2c_conferences.operator_id', '=', 'operator.user_id')
            ->leftJoin('files as poster_file', 'b2c_conferences.poster_file_id', '=', 'poster_file.file_id')
            ->leftJoin('b2c_conference_members', 'b2c_conferences.conference_id', '=', 'b2c_conference_members.conference_id')
            ->select(
                'b2c_conferences.conference_id',
                'b2c_conferences.uuid',
                'b2c_conferences.topic',
                'b2c_conferences.topic_description',
                'b2c_conferences.created_at',
                'b2c_conferences.start_time',
                'b2c_conferences.end_time',
                'b2c_conferences.forced',
                'b2c_conferences.operator_id',
                'poster_file.target as poster_file',
                'moderator.avatar as moderator_avatar',
                'moderator.first_name as moderator_first_name',
                'moderator.last_name as moderator_last_name',
            )
            ->where('b2c_conferences.start_time', '<=', Carbon::now()->addMinutes(config('app.conference_before_minutes')))
            ->where('b2c_conferences.end_time', '>=', now())
            ->distinct();

            if($isOnlyLearner){
                $current_conferences->where(function($query) use($auth_user) {
                    $query->where('b2c_conference_members.member_id', '=', $auth_user->user_id)
                    ->orWhere('b2c_conferences.is_free', '=' , 1);
                });
            }

            $current_conferences = $current_conferences->get()->map(function ($conference) use($isOnlyLearner, $auth_user, $language) {

                $levels = B2cConferenceLevel::leftJoin('course_levels_lang', 'b2c_conferences_levels.level_id', '=', 'course_levels_lang.level_id')
                ->select(
                    'course_levels_lang.level_name'
                )
                ->where('b2c_conferences_levels.conference_id', $conference->conference_id)
                ->where('course_levels_lang.lang_id', '=', $language->lang_id)
                ->get();

                $conference->levels = $levels;

                $conference->created_at_formatted = Carbon::parse($conference->created_at)
                    ->translatedFormat('H:i');
            
                $conference->start_time_formatted = Carbon::parse($conference->start_time)
                    ->translatedFormat('H:i');
            
                $conference->end_time_formatted = Carbon::parse($conference->end_time)
                    ->translatedFormat('H:i');

                $members = B2cConferenceMember::leftJoin('users', 'b2c_conference_members.member_id', '=', 'users.user_id')
                ->select(
                    'users.user_id',
                    'users.last_name',
                    'users.first_name',
                    'users.avatar'
                )
                ->where('conference_id', $conference->conference_id)
                ->get();

                $conference->members = $members;
            
                return $conference;
            });
        }

        return $current_conferences;
    }


    // ===== Урок скрыли / вернули: правка готового расписания групп =====
    // Расписание группы — заранее созданные плановые занятия (forced = 0).
    // Даты занятий не меняются: уроки сдвигаются по ним, как в очереди.
    // Прошедшие и запущенные вручную (forced = 1) занятия не трогаются.

    /** Будущие плановые занятия группы по времени */
    protected function futurePlannedConferences($groupId)
    {
        return Conference::where('group_id', $groupId)
            ->where('forced', 0)
            ->where('start_time', '>', Carbon::now()->format('Y-m-d H:i:s'))
            ->orderBy('start_time')
            ->orderBy('conference_id')
            ->lockForUpdate()
            ->get()
            ->values();
    }

    /** Перенести занятие на время другого (слота); уведомления — заново */
    protected function moveToSlot(Conference $conference, array $slot): void
    {
        if ($this->timeOf($conference->start_time) === $slot['start_time']) {
            return;
        }
        $conference->start_time = $slot['start_time'];
        $conference->end_time = $slot['end_time'];
        $conference->moved = $slot['moved'];
        $conference->notification_sent_day_before = 0;
        $conference->notification_sent_hour_before = 0;
        $conference->notification_sent = 0;
        $conference->save();
    }

    /** Время занятия строкой (start_time в модели — Carbon) */
    protected function timeOf($value): string
    {
        return Carbon::parse($value)->format('Y-m-d H:i:s');
    }

    protected function slotOf(Conference $conference): array
    {
        return [
            'start_time' => $this->timeOf($conference->start_time),
            'end_time' => $this->timeOf($conference->end_time),
            'moved' => $conference->moved,
        ];
    }

    /**
     * Следующее время после последнего занятия — по дням недели и часам
     * будущих занятий группы (так же их определяет форма группы)
     */
    protected function nextSlotAfter($conferences): array
    {
        $days = [];
        $source = $conferences->where('moved', 0)->isNotEmpty() ? $conferences->where('moved', 0) : $conferences;
        foreach ($source as $c) {
            $date = Carbon::parse($c->start_time);
            $days[$date->dayOfWeekIso] = $days[$date->dayOfWeekIso] ?? $date->format('H:i');
        }
        $selectedDays = collect($days)->map(fn ($time, $id) => ['id' => $id, 'start_time' => $time, 'selected' => true])->values()->all();

        $start = getNextDate(Carbon::parse($conferences->last()->start_time), $selectedDays);

        return [
            'start_time' => $start->format('Y-m-d H:i:s'),
            'end_time' => $start->copy()->addMinutes(config('app.conference_minute'))->format('Y-m-d H:i:s'),
            'moved' => 0,
        ];
    }

    /**
     * Урок скрыли, отправили в черновик или удаляют: убираем его из будущих
     * занятий групп, следующие уроки встают на освободившееся время.
     * Возвращает, сколько групп затронуто
     */
    public function removeLessonFromSchedules(int $lessonId): int
    {
        $groupIds = Conference::where('lesson_id', $lessonId)
            ->where('forced', 0)
            ->where('start_time', '>', Carbon::now()->format('Y-m-d H:i:s'))
            ->distinct()
            ->pluck('group_id');

        foreach ($groupIds as $groupId) {
            DB::transaction(function () use ($groupId, $lessonId) {
                $rows = $this->futurePlannedConferences($groupId);
                $pos = $rows->search(fn ($c) => (int) $c->lesson_id === $lessonId);
                if ($pos === false) {
                    return;
                }

                $slots = $rows->map(fn ($c) => $this->slotOf($c))->all();
                for ($i = $pos + 1; $i < $rows->count(); $i++) {
                    $this->moveToSlot($rows[$i], $slots[$i - 1]);
                }
                $rows[$pos]->delete();
            });
        }

        return $groupIds->count();
    }

    /**
     * Урок снова виден ученикам: ставим его в расписание групп уровня на его
     * место по порядку уроков, если группа до него ещё не дошла. Следующие
     * уроки сдвигаются на одно занятие, последнему — новое время по дням
     * группы. Возвращает, сколько групп затронуто
     */
    public function insertLessonIntoSchedules(int $lessonId): int
    {
        $lesson = Lesson::leftJoin('types_of_lessons', 'lessons.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
            ->join('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
            ->where('lessons.lesson_id', $lessonId)
            ->first(['lessons.lesson_id', 'course_sections.level_id', 'types_of_lessons.lesson_type_slug']);
        if (!$lesson) {
            return 0;
        }

        $sequence = $this->courseService->levelLessonSequence($lesson->level_id)
            ->pluck('lesson_id')->map(fn ($id) => (int) $id)->values()->all();
        $lessonIndex = array_search($lessonId, $sequence, true);
        if ($lessonIndex === false) {
            return 0;
        }
        $indexOf = fn ($id) => ($i = array_search((int) $id, $sequence, true)) === false ? -1 : $i;
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $operatorId = auth()->user()->user_id ?? null;
        $changed = 0;

        $groups = Group::where('level_id', $lesson->level_id)
            ->whereExists(function ($q) use ($now) {
                $q->select(DB::raw(1))->from('conferences')
                    ->whereColumn('conferences.group_id', 'groups.group_id')
                    ->where('conferences.forced', 0)
                    ->where('conferences.start_time', '>', $now);
            })
            ->get();

        foreach ($groups as $group) {
            // Группа проводит с учителем только такие уроки
            if (!$group->all_lessons_is_conference && !in_array($lesson->lesson_type_slug, ['conference', 'file_test'], true)) {
                continue;
            }
            // Урок раньше стартового урока группы
            if (!in_array($lessonId, $this->courseService->levelLessonIdsFrom($lesson->level_id, $group->start_lesson_id), true)) {
                continue;
            }

            $done = DB::transaction(function () use ($group, $lessonId, $lessonIndex, $indexOf, $now, $operatorId) {
                if (Conference::where('group_id', $group->group_id)->where('lesson_id', $lessonId)->exists()) {
                    return false;
                }
                // Группа уже прошла уроки после этого — назад не возвращаемся
                $passedMax = Conference::where('group_id', $group->group_id)
                    ->where('start_time', '<=', $now)
                    ->pluck('lesson_id')
                    ->map($indexOf)
                    ->max();
                if ($passedMax !== null && $passedMax > $lessonIndex) {
                    return false;
                }

                $rows = $this->futurePlannedConferences($group->group_id);
                if ($rows->isEmpty()) {
                    return false;
                }

                $slots = $rows->map(fn ($c) => $this->slotOf($c))->all();
                $slots[] = $this->nextSlotAfter($rows);
                $pos = $rows->search(fn ($c) => $indexOf($c->lesson_id) > $lessonIndex);
                $pos = $pos === false ? $rows->count() : $pos;

                // С конца, чтобы занятия не «наезжали» друг на друга
                for ($i = $rows->count() - 1; $i >= $pos; $i--) {
                    $this->moveToSlot($rows[$i], $slots[$i + 1]);
                }

                Conference::create([
                    'uuid'        => str_replace('-', '', (string) Str::uuid()),
                    'group_id'    => $group->group_id,
                    'lesson_id'   => $lessonId,
                    'forced'      => 0,
                    'moved'       => $slots[$pos]['moved'],
                    'operator_id' => $operatorId,
                    'mentor_id'   => $group->mentor_id,
                    'start_time'  => $slots[$pos]['start_time'],
                    'end_time'    => $slots[$pos]['end_time'],
                ]);

                return true;
            });

            $changed += $done ? 1 : 0;
        }

        return $changed;
    }

    /**
     * Генерирует массив Carbon дат для каждого урока курса.
     */
    private function generateScheduleDates(
        int $levelId, 
        string $startTime, 
        string $selectedDaysJson, 
        int $all_lessons_is_conference,
        array $targetLessonIds = [] // Добавили параметр для фильтрации конкретных уроков
    ): array {
        $rawDays = json_decode($selectedDaysJson, true);
        $selectedDays = collect($rawDays)->where('selected', true)->values()->toArray();

        if (empty($selectedDays)) {
            throw new \Exception("Не выбрано ни одного дня недели.");
        }

        $current = Carbon::parse($startTime);
        $selectedDayIds = array_column($selectedDays, 'id');

        if (!in_array($current->dayOfWeekIso, $selectedDayIds)) {
            $current = getNextDate($current, $selectedDays);
        } else {
            $todayConfig = collect($selectedDays)->firstWhere('id', $current->dayOfWeekIso);
            if (!empty($todayConfig['start_time'])) {
                [$hour, $minute] = explode(':', $todayConfig['start_time']);
                $current->setTime((int)$hour, (int)$minute, 0);
            }
        }

        // Черновики и скрытые уроки в расписание не попадают
        $lessonsQuery = Lesson::leftJoin('types_of_lessons', 'lessons.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
            ->join('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
            ->where('course_sections.level_id', '=', $levelId)
            ->forLearners();

        if ((int)$all_lessons_is_conference === 0) {
            $lessonsQuery->whereIn('types_of_lessons.lesson_type_slug', ['conference', 'file_test']);
        }

        // Если передан список конкретных ID уроков (например, только не прошедшие)
        if (!empty($targetLessonIds)) {
            $lessonsQuery->whereIn('lessons.lesson_id', $targetLessonIds);
        }

        $lessons = $lessonsQuery
            ->select(
                'lessons.lesson_id', 
                'course_sections.section_id', 
                'course_sections.sort_num', 
                'lessons.sort_num'
            )
            ->distinct()
            ->orderBy('course_sections.sort_num', 'asc')
            ->orderBy('lessons.sort_num', 'asc')
            ->get();

        $schedule = [];

        foreach ($lessons as $lesson) {
            $start = $current->copy();
            $end = $start->copy()->addMinutes(config('app.conference_minute'));

            $schedule[] = [
                'lesson_id'  => $lesson->lesson_id,
                'start_time' => $start->format('Y-m-d H:i:s'),
                'end_time'   => $end->format('Y-m-d H:i:s'),
            ];

            $current = getNextDate($current, $selectedDays);
        }

        return $schedule;
    }
}
?>