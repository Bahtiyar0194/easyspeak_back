<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Models\Course;
use App\Models\CourseLevel;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\Conference;
use App\Models\BoughtLesson;
use App\Models\Language;
use App\Models\UserOperation;
use App\Models\UserRequest;

use App\Services\ConferenceService;
use App\Services\ScheduleService;
use App\Services\NotificationService;

use Illuminate\Http\Request;
use Validator;
use DB;
use Carbon\Carbon;

class GroupController extends Controller
{
    protected $conferenceService;
    protected $scheduleService;

    public function __construct(Request $request, ConferenceService $conferenceService, ScheduleService $scheduleService)
    {
        $this->conferenceService = $conferenceService;
        $this->scheduleService = $scheduleService;
        app()->setLocale($request->header('Accept-Language'));
    }

    public function get_group_attributes(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $courses = Course::leftJoin('courses_lang', 'courses.course_id', '=', 'courses_lang.course_id')
        // Курсы платформы и своей школы (\App\Services\CourseAccess)
        ->where(fn ($q) => app(\App\Services\CourseAccess::class)->scopeVisible($q, auth('sanctum')->user()))
        ->where('courses.show_status_id', '=', 1)
        ->where('courses_lang.lang_id', '=', $language->lang_id)
        ->select(
            'courses.course_id',
            'courses.is_published',
            'courses_lang.course_name'
        )
        ->distinct()
        ->orderBy('courses.course_id', 'asc')
        ->get();


        foreach ($courses as $c => $course) {
            $levels = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->where('course_levels.is_available_always', '=', 0)
            ->where('course_levels.course_id', '=', $course->course_id)
            ->where('course_levels_lang.lang_id', '=', $language->lang_id)
            ->select(
                'course_levels.level_id',
                'course_levels_lang.level_name'
            )
            ->distinct()
            ->orderBy('course_levels.level_id', 'asc')
            ->get();

            $course->levels = $levels;
        }

        $operators = Group::leftJoin('users', 'users.user_id', '=', 'groups.operator_id')
        ->where('users.school_id', '=', auth()->user()->school_id)
        ->where('users.status_type_id', '!=', 2)
        ->select(
            'users.user_id',
            'users.first_name',
            'users.last_name',
            DB::raw("CONCAT(users.last_name, ' ', users.first_name) AS full_name"),
            'users.avatar'
        )
        ->distinct()
        ->orderBy('users.last_name', 'asc')
        ->get();

        $mentors = Group::leftJoin('users', 'users.user_id', '=', 'groups.mentor_id')
        ->where('users.school_id', '=', auth()->user()->school_id)
        ->where('users.status_type_id', '!=', 2)
        ->select(
            'users.user_id',
            'users.first_name',
            'users.last_name',
            DB::raw("CONCAT(users.last_name, ' ', users.first_name) AS full_name"),
            'users.avatar'
        )
        ->distinct()
        ->orderBy('users.last_name', 'asc')
        ->get();

        $all_mentors = DB::table('users')
            ->where('users.school_id', '=', auth()->user()->school_id)
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('users_roles')
                    ->whereColumn('users.user_id', 'users_roles.user_id')
                    ->whereIn('users_roles.role_type_id', [3, 4]);
            })
            ->select(
                'users.user_id',
                'users.first_name',
                'users.last_name',
                'users.avatar'
            )
            ->distinct()
            ->orderBy('users.last_name', 'asc')
            ->get();

        // Получаем статусы пользователя
        $statuses = DB::table('groups')
        ->leftJoin('types_of_status', 'groups.status_type_id', '=', 'types_of_status.status_type_id')
        ->leftJoin('types_of_status_lang', 'types_of_status.status_type_id', '=', 'types_of_status_lang.status_type_id')
        ->where('types_of_status_lang.lang_id', '=', $language->lang_id)
        ->where('groups.status_type_id', '!=', \App\Services\GroupStatus::removedId())
        ->select(
            'groups.status_type_id',
            'types_of_status_lang.status_type_name'
        )
        ->groupBy('groups.status_type_id', 'types_of_status_lang.status_type_name')
        ->get();

        $attributes = new \stdClass();

        $attributes->courses = $courses;
        $attributes->group_operators = $operators;
        $attributes->group_mentors = $mentors;
        $attributes->all_mentors = $all_mentors;
        $attributes->group_statuses = $statuses;

        return response()->json($attributes, 200);
    }

    public function get_groups(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();
        $per_page = $request->per_page ? $request->per_page : 10;
        // Получаем параметры сортировки
        $sortKey = $request->input('sort_key', 'created_at');  // Поле для сортировки по умолчанию
        $sortDirection = $request->input('sort_direction', 'asc');  // Направление по умолчанию

        $groups = Group::leftJoin('users as mentor', 'groups.mentor_id', '=', 'mentor.user_id')
            ->leftJoin('users as operator', 'groups.operator_id', '=', 'operator.user_id')
            ->leftJoin('schools', 'schools.school_id', '=', 'mentor.school_id')
            ->leftJoin('course_levels', 'groups.level_id', '=', 'course_levels.level_id')
            ->leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->leftJoin('courses', 'course_levels.course_id', '=', 'courses.course_id')
            ->leftJoin('courses_lang', 'courses.course_id', '=', 'courses_lang.course_id')
            ->leftJoin('types_of_status', 'types_of_status.status_type_id', '=', 'groups.status_type_id')
            ->leftJoin('types_of_status_lang', 'types_of_status_lang.status_type_id', '=', 'types_of_status.status_type_id')
            ->select(
                'groups.group_id',
                'groups.group_name',
                'groups.group_description',
                'groups.created_at',
                'groups.started_at',
                'groups.current_price',
                'groups.first_lesson_free',
                'groups.is_legal',
                'course_levels_lang.level_name',
                'courses_lang.course_name',
                'mentor.first_name as mentor_first_name',
                'mentor.last_name as mentor_last_name',
                'mentor.avatar as mentor_avatar',
                'operator.first_name as operator_first_name',
                'operator.last_name as operator_last_name',
                'operator.avatar as operator_avatar',
                // Участники архивной группы тоже считаются (у них статус «В архиве»)
                DB::raw('(SELECT COUNT(*) FROM group_members WHERE group_members.group_id = groups.group_id AND group_members.status_type_id IN (' . implode(',', \App\Services\GroupStatus::memberStatuses()) . ')) as members_count'),
                DB::raw('(groups.status_type_id = ' . \App\Services\GroupStatus::archivedId() . ') as is_archived'),
                'types_of_status.color as status_color',
                'types_of_status_lang.status_type_name'
            )
            ->where('mentor.school_id', '=', auth()->user()->school_id)
            ->where('course_levels_lang.lang_id', '=', $language->lang_id)
            ->where('courses_lang.lang_id', '=', $language->lang_id)
            ->where('types_of_status_lang.lang_id', '=', $language->lang_id)
            ->orderBy($sortKey, $sortDirection);

            // Получаем текущего аутентифицированного пользователя
            $auth_user = auth()->user();
            $isOwner = $auth_user->hasRole(['school_owner']);
            $isAdmin = $auth_user->hasRole(['school_admin']);
            $isMentor = $auth_user->hasRole(['mentor']);

            if(!$isOwner && !$isAdmin && $isMentor){
                $groups->where('groups.mentor_id', '=', auth()->user()->user_id);
            }


        $group_name = $request->group_name;
        $course_id = $request->course_id;
        $levels_id = $request->levels;
        $operators_id = $request->operators;
        $mentors_id = $request->mentors;
        $statuses_id = $request->statuses;
        $created_at_from = $request->created_at_from;
        $created_at_to = $request->created_at_to;

        if (!empty($group_name)) {
            $groups->where('groups.group_name', 'LIKE', '%' . $group_name . '%');
        }

        if (!empty($course_id)) {
            $groups->where('courses.course_id', $course_id);
        }

        if (!empty($levels_id)) {
            $groups->whereIn('course_levels.level_id', $levels_id);
        }

        if(!empty($operators_id)){
            $groups->whereIn('groups.operator_id', $operators_id);
        }

        if(!empty($mentors_id)){
            $groups->whereIn('groups.mentor_id', $mentors_id);
        }

        // Фильтрация по статусу
        if (!empty($statuses_id)) {
            $groups->whereIn('groups.status_type_id', $statuses_id);
        }

        // Удалённые (мягко) группы не показываются никогда. Активные и архивные —
        // одним списком; отделить их можно фильтром по статусу
        $groups->where('groups.status_type_id', '!=', \App\Services\GroupStatus::removedId());

        if ($created_at_from && $created_at_to) {
            $groups->whereBetween('groups.created_at', [$created_at_from . ' 00:00:00', $created_at_to . ' 23:59:00']);
        }

        if ($created_at_from) {
            $groups->where('groups.created_at', '>=', $created_at_from . ' 00:00:00');
        }

        if ($created_at_to) {
            $groups->where('groups.created_at', '<=', $created_at_to . ' 23:59:00');
        }

        $page = $groups->paginate($per_page)->onEachSide(1);
        $this->attachMembersPreview($page->getCollection());

        return response()->json($page, 200);
    }

    // Сколько аватарок участников показывать в списке групп (остальные — «+N»)
    const MEMBERS_PREVIEW = 3;

    /**
     * Первые участники каждой группы страницы — для стопки аватарок в списке.
     * Один запрос на всю страницу, а не на каждую группу
     */
    protected function attachMembersPreview($groups): void
    {
        $ids = $groups->pluck('group_id')->all();
        if (!$ids) {
            return;
        }

        $members = DB::table('group_members')
            ->join('users', 'users.user_id', '=', 'group_members.member_id')
            ->whereIn('group_members.group_id', $ids)
            ->whereIn('group_members.status_type_id', \App\Services\GroupStatus::memberStatuses())
            ->orderBy('group_members.group_id')
            ->orderBy('group_members.id')
            ->select('group_members.group_id', 'users.user_id', 'users.first_name', 'users.last_name', 'users.avatar')
            ->get()
            ->groupBy('group_id');

        foreach ($groups as $group) {
            $all = $members[$group->group_id] ?? collect();

            // Все участники через запятую — подсказка при наведении на стопку
            $group->members_names = $all
                ->map(fn ($m) => trim(html_entity_decode($m->last_name . ' ' . $m->first_name, ENT_QUOTES)))
                ->implode(', ');

            $group->members_preview = $all
                ->take(self::MEMBERS_PREVIEW)
                ->map(fn ($m) => [
                    'user_id' => $m->user_id,
                    'first_name' => $m->first_name,
                    'last_name' => $m->last_name,
                    'avatar' => $m->avatar,
                ])
                ->values();
        }
    }

    /**
     * Группа принадлежит школе пользователя (школа группы — школа её учителя).
     * Суперадмин видит группы любой школы
     */
    protected function groupInUserSchool($groupId): bool
    {
        $user = auth()->user();
        $schoolId = DB::table('groups')
            ->join('users as mentor', 'mentor.user_id', '=', 'groups.mentor_id')
            ->where('groups.group_id', $groupId)
            ->value('mentor.school_id');

        if ($schoolId === null) {
            return false;
        }

        return $user->hasRole('super_admin') || (int) $schoolId === (int) $user->school_id;
    }

    public function get_group(Request $request)
    {
        $auth_user = auth()->user();

        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        if (!$this->groupInUserSchool($request->group_id)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $group = Group::select(
                'groups.group_id',
                'groups.group_name',
                'groups.group_description',
                'groups.level_id',
                'groups.start_lesson_id',
                'groups.created_at',
                'groups.started_at',
                'groups.current_price',
                'groups.first_lesson_free',
                'groups.all_lessons_is_conference',
                'groups.is_legal',
                'groups.mentor_id',
                'groups.operator_id',
                // Группа в архиве — в карточке «Вернуть» / «Удалить» вместо правки
                DB::raw('(groups.status_type_id = ' . \App\Services\GroupStatus::archivedId() . ') as is_archived')
            )
            ->where('groups.group_id', '=', $request->group_id)
            ->where('groups.status_type_id', '!=', \App\Services\GroupStatus::removedId())
            ->first();

        if (!$group) {
            return response()->json(['message' => 'Not found'], 404);
        }

        // Участники архивной группы — со статусом «В архиве», их тоже показываем
        $members = GroupMember::where('group_id', '=', $request->group_id)
            ->whereIn('group_members.status_type_id', \App\Services\GroupStatus::memberStatuses())
            ->leftJoin('users as member', 'group_members.member_id', '=', 'member.user_id')
            ->select(
                'member.user_id',
                'member.last_name',
                'member.first_name',
                'member.avatar'
            )
            ->get();

        $mentor = User::find($group->mentor_id);
        $operator = User::find($group->operator_id);

        $level = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
        ->where('course_levels.level_id', '=', $group->level_id)
        ->where('course_levels_lang.lang_id', '=', $language->lang_id)
        ->select(
            'course_levels.course_id',
            'course_levels.level_id',
            'course_levels_lang.level_name'
        )
        ->distinct()
        ->first();

        $group->start_date = date('Y-m-d', strtotime($group->started_at));
        $group->start_time = date('H:i', strtotime($group->started_at));

        $group->group_members = $members;
        $group->level = $level;
        $group->mentor = $mentor->only(['last_name', 'first_name', 'avatar']);
        $group->operator = $operator->only(['last_name', 'first_name', 'avatar']);

        $group->schedule = $this->scheduleService->getSchedule($request, $auth_user->user_id, $language->lang_id, false, $group->group_id);

        // 1. Собираем уникальные start_time для каждого выбранного дня недели
        $selectedDays = [];

        foreach ($group->schedule as $conference) {
            if ((int)$conference->moved === 0 && $conference->start_time >= now()) {
                $carbon = Carbon::parse($conference->start_time);
                $dayNum = $carbon->dayOfWeekIso; // 1 (Пн) .. 7 (Вс)

                // Сохраняем время (ЧЧ:ММ) для каждого найденного дня недели
                if (!isset($selectedDays[$dayNum])) {
                    $selectedDays[$dayNum] = $carbon->format('H:i');
                }
            }
        }

        // 2. Формируем итоговый массив из всех 7 дней недели для фронтенда
        $daysOfWeek = [
            1 => ['id' => 1, 'name' => 'weekdays.monday.even'],
            2 => ['id' => 2, 'name' => 'weekdays.tuesday.even'],
            3 => ['id' => 3, 'name' => 'weekdays.wednesday.even'],
            4 => ['id' => 4, 'name' => 'weekdays.thursday.even'],
            5 => ['id' => 5, 'name' => 'weekdays.friday.even'],
            6 => ['id' => 6, 'name' => 'weekdays.saturday.even'],
            7 => ['id' => 7, 'name' => 'weekdays.sunday.even'],
        ];

        $resultDays = [];

        foreach ($daysOfWeek as $id => $dayData) {
            $isSelected = isset($selectedDays[$id]);

            $resultDays[] = [
                'id'         => $dayData['id'],
                'name'       => $dayData['name'],
                'start_time' => $isSelected ? $selectedDays[$id] : '',
                'selected'   => $isSelected,
            ];
        }

        // Присваиваем результат
        $group->days = $resultDays;

        // С какого урока начинается программа группы; менять можно, пока
        // не прошёл ни один урок
        $group->start_lesson = $group->start_lesson_id
            ? Lesson::join('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
                ->where('lessons.lesson_id', $group->start_lesson_id)
                ->first(['lessons.lesson_id', 'lessons.lesson_name', 'course_sections.section_name'])
            : null;
        $group->start_lesson_locked = $this->startLessonLocked($group->group_id);

        // Ссылка-приглашение — только персоналу: администрации и учителю этой группы
        $invites = app(\App\Services\GroupInvite::class);
        $inviteGroup = $invites->findGroup($group->group_id);
        $group->can_invite = $invites->canManage($auth_user, $inviteGroup);
        $group->invite_token = $group->can_invite ? $inviteGroup->invite_token : null;
        $group->makeVisible('invite_token');

        return response()->json($group, 200);
    }

    public function create(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();
        $rules = [];

        if ($request->step == 1) {
            $rules = [
                'group_name' => 'required|string|between:3,300',
                'course_id' => 'required|numeric',
                // Уровень курса, который школа видит (свой курс или курс платформы)
                'level_id' => ['required', 'numeric', function ($attribute, $value, $fail) {
                    $access = app(\App\Services\CourseAccess::class);
                    $course = $access->findCourse($access->courseIdByLevel($value));
                    if (!$access->canView(auth()->user(), $course)) {
                        $fail(trans('validation.exists'));
                    }
                }],
                'mentor_id' => 'required|numeric',
                'is_legal' => 'required|boolean',
                'lesson_price' => 'required|numeric|min:0',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 1
            ], 200);
        } 
        elseif ($request->step == 2) {
            $rules = [
                'start_date' => 'required|date|after_or_equal:today',
                'start_lesson_id' => $this->startLessonRule($request->level_id),
                'step' => 'required|numeric',
            ];

            $selected_days = json_decode($request->selected_days);

            $selected_day = false;

            foreach ($selected_days as $key => $day) {
                if($day->selected === true){
                    $selected_day = true;
                    break;
                }
            }

            if($selected_day === false){
                $rules['selected_day'] = 'required';
            }

            if($selected_day === true){
                $start_time = true;

                foreach ($selected_days as $key => $day) {
                    if($day->selected === true && $day->start_time == ''){
                        $start_time = false;
                        break;
                    }
                }

                if($start_time === false){
                    $rules['start_time'] = 'required|date_format:H:i';
                }
            }

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 2
            ], 200);
        }
        elseif ($request->step == 3) {
            $rules = [
                'members_count' => 'required|numeric|min:1',
                'members' => 'required',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            $mentor = User::find($request->mentor_id);
            $level = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->where('course_levels.level_id', '=', $request->level_id)
            ->where('course_levels_lang.lang_id', '=', $language->lang_id)
            ->select(
                'course_levels.level_id',
                'course_levels_lang.level_name'
            )
            ->distinct()
            ->first();

            if (!$mentor || !$level) {
                return response()->json(['error' => 'Mentor or level not found.'], 404);
            }

            $group_members = json_decode($request->members);
            $already_members = [];

            foreach ($group_members as $member) {
                $searchLevelGroup = GroupMember::leftJoin('groups', 'group_members.group_id', '=', 'groups.group_id')
                ->where('group_members.status_type_id', '=', 1)
                ->where('group_members.member_id', '=', $member->user_id)
                ->where('groups.level_id', '=', $level->level_id)
                ->select(
                    'groups.group_name'
                )
                ->first();

                if(isset($searchLevelGroup)){
                    array_push($already_members, [
                            'user_id' => $member->user_id,
                            'first_name' => $member->first_name,
                            'last_name' => $member->last_name,
                            'group_name' => $searchLevelGroup->group_name
                    ]);
                }
            }

            if(count($already_members) > 0){
                return response()->json(['error' => 'already_members', 'members' => $already_members], 422);
            }

            return response()->json([
                'step' => 3,
                'data' => [
                    'group_name' => $request->group_name,
                    'group_description' => $request->group_description,
                    'level_name' => $level->level_name,
                    'mentor' => $mentor ? $mentor->only(['last_name', 'first_name', 'avatar']) : null,
                    'members' => $request->members
                ]
            ]);
        } elseif ($request->step == 4) {

            $mentor = User::find($request->mentor_id);

            $level = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->where('course_levels.level_id', '=', $request->level_id)
            ->where('course_levels_lang.lang_id', '=', $language->lang_id)
            ->select(
                'course_levels.level_id',
                'course_levels_lang.level_name'
            )
            ->distinct()
            ->first();

            if (!$mentor || !$level) {
                return response()->json(['error' => 'Mentor or level not found.'], 404);
            }

            $group_members = json_decode($request->members);
            $member_names = [];

            if (count($group_members) > 0) {

                $new_group = new Group();
                $new_group->operator_id = auth()->user()->user_id;
                $new_group->mentor_id = $request->mentor_id;
                $new_group->is_legal = $request->is_legal;
                $new_group->group_name = $request->group_name;
                $new_group->group_description = $request->group_description;
                $new_group->level_id = $level->level_id;
                $new_group->started_at = $request->start_date.' 00:00:00';
                $new_group->current_price = $request->lesson_price;
                $new_group->first_lesson_free = isset($request->first_lesson_free) ? 1 : 0;
                $new_group->all_lessons_is_conference = isset($request->all_lessons_is_conference) ? 1 : 0;
                $new_group->start_lesson_id = $this->startLessonId($request->start_lesson_id, $level->level_id);
                $new_group->save();

                $this->conferenceService->createConferences($new_group->group_id, $new_group->level_id, $new_group->started_at, $request->selected_days, $new_group->all_lessons_is_conference, $new_group->start_lesson_id);

                foreach ($group_members as $member) {
                    $new_member = new GroupMember();
                    $new_member->group_id = $new_group->group_id;
                    $new_member->member_id = $member->user_id;
                    $new_member->save();

                    // Сохранение имен участников
                    $member_names[] = $member->last_name . ' ' . $member->first_name;
                }

                if(isset($request->first_lesson_free)){
                    $this->grantFirstFreeLesson($new_group->group_id, collect($group_members)->pluck('user_id')->all());
                }

                $description = "<p><span>Название группы:</span> <b>{$new_group->group_name}</b></p>
                <p><span>Куратор:</span> <b>{$mentor->last_name} {$mentor->first_name}</b></p>
                <p><span>Категория группы:</span> <b>{$level->level_name}</b></p>
                <p><span>Участники:</span> <b>" . implode(", ", $member_names) . "</b></p>";

                $user_operation = new UserOperation();
                $user_operation->operator_id = auth()->user()->user_id;
                $user_operation->operation_type_id = 3;
                $user_operation->description = $description;
                $user_operation->save();

                // Ученикам — «вас добавили в группу», учителю — «вы учитель группы»
                $notifications = app(NotificationService::class);
                $groupParams = [
                    'group' => $new_group->group_name,
                    'level' => $level->level_name,
                    'mentor' => trim($mentor->last_name . ' ' . $mentor->first_name),
                ];

                $notifications->send(
                    collect($group_members)->pluck('user_id')->all(),
                    'group_added',
                    $groupParams,
                    '/dashboard/schedule',
                    auth()->user()->user_id
                );

                $notifications->send(
                    [$new_group->mentor_id],
                    'group_mentor_assigned',
                    $groupParams + ['members' => count($group_members)],
                    '/dashboard/users-groups',
                    auth()->user()->user_id
                );

                // Номер новой группы — чтобы подсветить её в списке
                return response()->json(['success' => true, 'group_id' => $new_group->group_id], 200);
            }
        }
    }

    public function update(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();
        $rules = [];

        if (!$this->groupInUserSchool($request->group_id)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        // Архивную группу не меняют: сначала «Вернуть из архива»; удалённой — нет
        $currentStatus = (int) Group::where('group_id', $request->group_id)->value('status_type_id');
        if ($currentStatus === \App\Services\GroupStatus::removedId()) {
            return response()->json(['message' => 'Not found'], 404);
        }
        if ($currentStatus === \App\Services\GroupStatus::archivedId()) {
            return response()->json(['message' => trans('auth.group_is_archived')], 409);
        }

        if ($request->step == 1) {
            $rules = [
                'group_name' => 'required|string|between:3,300',
                'course_id' => 'required|numeric',
                // Уровень курса, который школа видит (свой курс или курс платформы)
                'level_id' => ['required', 'numeric', function ($attribute, $value, $fail) {
                    $access = app(\App\Services\CourseAccess::class);
                    $course = $access->findCourse($access->courseIdByLevel($value));
                    if (!$access->canView(auth()->user(), $course)) {
                        $fail(trans('validation.exists'));
                    }
                }],
                'mentor_id' => 'required|numeric',
                'is_legal' => 'required|boolean',
                'lesson_price' => 'required|numeric|min:0',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 1
            ], 200);
        } 
        elseif ($request->step == 2) {
            $rules = [
                'start_date' => 'required|date',
                'step' => 'required|numeric',
            ];

            // Стартовый урок меняется, пока у группы не прошёл ни один урок
            if (!$this->startLessonLocked($request->group_id)) {
                $rules['start_lesson_id'] = $this->startLessonRule($request->level_id);
            }

            $selected_days = json_decode($request->selected_days);

            $selected_day = false;

            foreach ($selected_days as $key => $day) {
                if($day->selected === true){
                    $selected_day = true;
                    break;
                }
            }

            if($selected_day === false){
                $rules['selected_day'] = 'required';
            }

            if($selected_day === true){
                $start_time = true;

                foreach ($selected_days as $key => $day) {
                    if($day->selected === true && $day->start_time == ''){
                        $start_time = false;
                        break;
                    }
                }

                if($start_time === false){
                    $rules['start_time'] = 'required|date_format:H:i';
                }
            }

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 2
            ], 200);
        }
        elseif ($request->step == 3) {
            $rules = [
                'members_count' => 'required|numeric|min:1',
                'members' => 'required',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            $mentor = User::find($request->mentor_id);
            $level = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->where('course_levels.level_id', '=', $request->level_id)
            ->where('course_levels_lang.lang_id', '=', $language->lang_id)
            ->select(
                'course_levels.level_id',
                'course_levels_lang.level_name'
            )
            ->distinct()
            ->first();

            if (!$mentor || !$level) {
                return response()->json(['error' => 'Mentor or level not found.'], 404);
            }

            $group_members = json_decode($request->members);
            $already_members = [];

            foreach ($group_members as $member) {
                $searchLevelGroup = GroupMember::leftJoin('groups', 'group_members.group_id', '=', 'groups.group_id')
                ->where('group_members.status_type_id', '=', 1)
                ->where('group_members.member_id', '=', $member->user_id)
                ->where('groups.level_id', '=', $level->level_id)
                ->where('groups.group_id', '!=', $request->group_id)
                ->select(
                    'groups.group_name'
                )
                ->first();

                if(isset($searchLevelGroup)){
                    array_push($already_members, [
                            'user_id' => $member->user_id,
                            'first_name' => $member->first_name,
                            'last_name' => $member->last_name,
                            'group_name' => $searchLevelGroup->group_name
                    ]);
                }
            }

            if(count($already_members) > 0){
                return response()->json(['error' => 'already_members', 'members' => $already_members], 422);
            }

            return response()->json([
                'step' => 3,
                'data' => [
                    'group_name' => $request->group_name,
                    'group_description' => $request->group_description,
                    'level_name' => $level->level_name,
                    'mentor' => $mentor ? $mentor->only(['last_name', 'first_name', 'avatar']) : null,
                    'members' => $request->members
                ]
            ]);
        } elseif ($request->step == 4) {

            //$isOwner = auth()->user()->hasRole(['super_admin', 'school_owner']);

            $mentor = User::find($request->mentor_id);
            $level = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->where('course_levels.level_id', '=', $request->level_id)
            ->where('course_levels_lang.lang_id', '=', $language->lang_id)
            ->select(
                'course_levels.level_id',
                'course_levels_lang.level_name'
            )
            ->distinct()
            ->first();

            if (!$mentor || !$level) {
                return response()->json(['error' => 'Mentor or level not found.'], 404);
            }

            $edit_group = Group::find($request->group_id);
            // Для уведомления «вас назначили учителем группы»
            $previousMentorId = $edit_group->mentor_id;

            // Стартовый урок: пока не прошёл ни один урок — как выбрали (если поле
            // пришло); иначе прежний. Сменили уровень — прежний урок к нему не
            // относится, сбрасываем
            if (!$this->startLessonLocked($edit_group->group_id) && $request->has('start_lesson_id')) {
                $edit_group->start_lesson_id = $this->startLessonId($request->start_lesson_id, $request->level_id);
            } elseif ((int) $edit_group->level_id !== (int) $request->level_id) {
                $edit_group->start_lesson_id = null;
            }
            $edit_group->operator_id = auth()->user()->user_id;
            $edit_group->mentor_id = $request->mentor_id;
            $edit_group->is_legal = $request->is_legal;
            $edit_group->group_name = $request->group_name;
            $edit_group->group_description = $request->group_description;
            $edit_group->level_id = $request->level_id;            
            $edit_group->started_at = $request->start_date.' 00:00:00';
            $edit_group->current_price = $request->lesson_price;
            $edit_group->first_lesson_free = isset($request->first_lesson_free) ? 1 : 0;
            $edit_group->all_lessons_is_conference = isset($request->all_lessons_is_conference) ? 1 : 0;
            $edit_group->status_type_id = 1; //$isOwner ? 1 : 16;
            $edit_group->save();

            $this->conferenceService->editConferences(
                $edit_group->group_id, 
                $edit_group->level_id, 
                $edit_group->started_at, 
                $request->selected_days, 
                $edit_group->all_lessons_is_conference,
                $request->schedule_option,
                $edit_group->start_lesson_id
            );

            // Извлекаем user_id из переданных данных
            $newMemberIds = collect(json_decode($request->members))->pluck('user_id')->toArray();

            // Получаем текущих участников группы
            $currentMembers = GroupMember::where('group_id', $request->group_id)
            ->where('status_type_id', '=', 1)
            ->pluck('member_id')
            ->toArray();

            // Определяем бывших участников (были в группе, но их нет в новом массиве)
            $formerMembers = array_diff($currentMembers, $newMemberIds);

            // Определяем новых участников (есть в новом массиве, но их нет в группе)
            $newMembersToAdd = array_diff($newMemberIds, $currentMembers);

            //Бывших участников пока не удаляем, назначим статус на удаление
            GroupMember::whereIn('member_id', $formerMembers)
            ->where('group_id', $request->group_id)
            ->where('status_type_id', '=', 1)
            ->update(['status_type_id' => 15]);
        
            // Добавляем новых участников
            foreach ($newMembersToAdd as $memberId) {
                $new_member = new GroupMember();
                $new_member->group_id = $edit_group->group_id;
                $new_member->member_id = $memberId;
                $new_member->status_type_id = 1; //$isOwner ? 1 : 12;
                $new_member->save();
            }

            // Бесплатный урок — всем действующим участникам, у кого его ещё нет:
            // и новым, и тем, кто был в группе, когда галочку включили позже.
            // После пересборки расписания уроки-конференции могли смениться
            if(isset($request->first_lesson_free)){
                $activeMemberIds = GroupMember::where('group_id', $edit_group->group_id)
                    ->where('status_type_id', '=', 1)
                    ->pluck('member_id')
                    ->all();

                $this->grantFirstFreeLesson($edit_group->group_id, $activeMemberIds);
            }

            // Обрабатываем неизменных участников (если требуется)
            $unchangedMembers = array_intersect($currentMembers, $newMemberIds);
            // foreach ($unchangedMembers as $memberId) {
            //     GroupMember::where('member_id', $memberId)
            //         ->where('group_id', $request->group_id)
            //         ->update(['status_type_id' => 1]);
            // }

            // Извлечение новых участников
            $new_members_name = User::whereIn('users.user_id', $newMembersToAdd)
                ->get()
                ->map(function ($user) {
                    return "{$user->last_name} {$user->first_name}";
                })
                ->toArray();

            // Извлечение бывших участников
            $former_members_name = User::whereIn('users.user_id', $formerMembers)
                ->get()
                ->map(function ($user) {
                    return "{$user->last_name} {$user->first_name}";
                })
                ->toArray();

            // Извлечение неизменных участников
            $unchanged_members_name = User::whereIn('users.user_id', $unchangedMembers)
                ->get()
                ->map(function ($user) {
                    return "{$user->last_name} {$user->first_name}";
                })
                ->toArray();

            // Формирование описания
            $description = "<p><span>Название группы:</span> <b>" . e($request->group_name) . "</b></p>
            <p><span>Куратор:</span> <b>" . $mentor->last_name . " " . $mentor->first_name . "</b></p>
            <p><span>Категория группы:</span> <b>{$level->level_name}</b></p>
            <p><span>Новые участники:</span> <b>" . implode(', ', $new_members_name) . "</b></p>
            <p><span>Бывшие участники:</span> <b>" . implode(', ', $former_members_name) . "</b></p>
            <p><span>Неизменные участники:</span> <b>" . implode(', ', $unchanged_members_name) . "</b></p>";

            $user_operation = new UserOperation();
            $user_operation->operator_id = auth()->user()->user_id;
            $user_operation->operation_type_id = 4;
            $user_operation->description = $description;
            $user_operation->save();

            // Новым ученикам — «вас добавили в группу»; новому учителю —
            // «вы учитель группы»; прежнему учителю — «в группу добавлены ученики»
            $notifications = app(NotificationService::class);
            $groupParams = [
                'group' => $edit_group->group_name,
                'level' => $level->level_name,
                'mentor' => trim($mentor->last_name . ' ' . $mentor->first_name),
            ];

            $notifications->send(
                array_values($newMembersToAdd),
                'group_added',
                $groupParams,
                '/dashboard/schedule',
                auth()->user()->user_id
            );

            if ((int) $previousMentorId !== (int) $edit_group->mentor_id) {
                $notifications->send(
                    [$edit_group->mentor_id],
                    'group_mentor_assigned',
                    $groupParams + ['members' => count($newMemberIds)],
                    '/dashboard/users-groups',
                    auth()->user()->user_id
                );
            } elseif (count($newMembersToAdd) > 0) {
                $notifications->send(
                    [$edit_group->mentor_id],
                    'group_members_added',
                    $groupParams + ['count' => count($newMembersToAdd)],
                    '/dashboard/users-groups',
                    auth()->user()->user_id
                );
            }

            // $owner =

            // $user_request = new UserRequest();
            // $user_request->operator_id = auth()->user()->user_id;
            // $user_request->recipient_id = 
            // $user_request->request_type_id = 1;
            // $user_request->description = $description;
            // $user_request->save();

            return response()->json('success', 200);
        }
    }

    public function set_free_lessons(Request $request)
    {
        $members = GroupMember::get();

        foreach ($members as $key => $member) {
            $conferences = Conference::where('group_id', '=', $member->group_id)
            ->orderBy('start_time', 'asc')
            ->limit(12)
            ->get();

            foreach ($conferences as $c => $conference) {
                $exists = BoughtLesson::where('lesson_id', $conference->lesson_id)
                ->where('learner_id', $member->member_id)
                ->exists();

                if (!$exists) {
                    BoughtLesson::create([
                        'learner_id' => $member->member_id,
                        'lesson_id'  => $conference->lesson_id,
                        'iniciator_id' => $member->member_id,
                        'is_free'    => 1,
                    ]);
                }
            }
        }

        echo 123;
    }

    public function save_payments(Request $request){
        $validator = Validator::make($request->all(), [
            'payments_count' => 'required|numeric|min:1',
            'payments' => 'required'
        ]);

        if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
        }

        $payments = json_decode($request->payments);

        if (!is_array($payments)) {
            return response()->json(['message' => 'Invalid payments'], 422);
        }

        // Оплаты — только для учеников своей школы и уроков курсов, которые
        // школа видит. Если хоть одна запись чужая — ничего не сохраняем
        $auth_user = auth()->user();
        if (!$auth_user->hasRole('super_admin')) {
            $access = app(\App\Services\CourseAccess::class);
            $learnerIds = collect($payments)->pluck('user_id')->unique();
            $lessonIds = collect($payments)->pluck('lesson_id')->unique();

            $ownLearners = User::whereIn('user_id', $learnerIds)
                ->where('school_id', $auth_user->school_id)
                ->count();

            $lessonCourses = DB::table('lessons')
                ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
                ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
                ->whereIn('lessons.lesson_id', $lessonIds)
                ->pluck('course_levels.course_id', 'lessons.lesson_id');

            $lessonsOk = $lessonCourses->count() === $lessonIds->count()
                && $lessonCourses->unique()->every(fn ($courseId) => $access->canView($auth_user, $access->findCourse($courseId)));

            if ($ownLearners !== $learnerIds->count() || !$lessonsOk) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        foreach ($payments as $key => $payment) {

            $exists = BoughtLesson::where('lesson_id', $payment->lesson_id)
            ->where('learner_id', $payment->user_id)
            ->exists();

            if($payment->checked === true){
                if(!$exists){
                    BoughtLesson::create([
                        'learner_id' => $payment->user_id,
                        'lesson_id'  => $payment->lesson_id,
                        'iniciator_id' => auth()->user()->user_id,
                        'is_free'    => 0,
                    ]);
                }
            }
            else{
                if($exists){
                    BoughtLesson::where('lesson_id', $payment->lesson_id)
                    ->where('learner_id', $payment->user_id)
                    ->delete();
                }
            }
        }

        return response()->json('success', 200);
    }

    // ===== Стартовый урок группы (groups.start_lesson_id) =====

    /** Урок уровня в мастере группы: для выбора «Начать с урока», по порядку */
    public function level_lessons(Request $request)
    {
        $access = app(\App\Services\CourseAccess::class);
        $course = $access->findCourse($access->courseIdByLevel($request->level_id));
        if (!$course || !$access->canView(auth()->user(), $course)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $lessons = Lesson::join('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
            ->leftJoin('types_of_lessons', 'lessons.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
            ->where('course_sections.level_id', $request->level_id)
            ->forLearners()
            ->orderBy('course_sections.sort_num', 'asc')
            ->orderBy('lessons.sort_num', 'asc')
            ->get([
                'lessons.lesson_id',
                'lessons.lesson_name',
                'course_sections.section_id',
                'course_sections.section_name',
                'types_of_lessons.lesson_type_slug',
            ])
            ->map(fn ($l) => [
                'lesson_id' => $l->lesson_id,
                'lesson_name' => $l->lesson_name,
                'section_id' => $l->section_id,
                'section_name' => $l->section_name,
                // Урок с учителем: попадает в расписание и без «все уроки — конференции»
                'is_conference' => in_array($l->lesson_type_slug, ['conference', 'file_test'], true),
            ]);

        return response()->json($lessons, 200);
    }

    /** Правило проверки: пусто (с первого урока) или урок этого уровня */
    protected function startLessonRule($levelId): array
    {
        return ['nullable', 'numeric', function ($attribute, $value, $fail) use ($levelId) {
            $inLevel = Lesson::join('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
                ->where('lessons.lesson_id', $value)
                ->where('course_sections.level_id', $levelId)
                ->forLearners()
                ->exists();
            if (!$inLevel) {
                $fail(trans('validation.exists'));
            }
        }];
    }

    /** Значение для сохранения: урок уровня или null (первый урок — тоже null) */
    protected function startLessonId($value, $levelId): ?int
    {
        if (!$value) {
            return null;
        }

        $ids = app(\App\Services\CourseService::class)->levelLessonIdsFrom($levelId);
        if (!in_array((int) $value, $ids, true) || (int) $value === ($ids[0] ?? null)) {
            return null;
        }

        return (int) $value;
    }

    /** У группы уже прошёл хотя бы один урок — стартовый урок не меняется */
    protected function startLessonLocked($groupId): bool
    {
        return Conference::where('group_id', $groupId)
            ->where('start_time', '<=', now())
            ->exists();
    }

    /** «Первый урок бесплатно» — см. GroupInvite::grantFirstFreeLesson */
    protected function grantFirstFreeLesson($group_id, array $memberIds): void
    {
        app(\App\Services\GroupInvite::class)->grantFirstFreeLesson($group_id, $memberIds, auth()->user()->user_id);
    }
}