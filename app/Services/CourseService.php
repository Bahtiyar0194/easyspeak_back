<?php
namespace App\Services;
use App\Models\User;
use App\Models\School;
use App\Models\Course;
use App\Models\CourseLevel;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\LessonMaterial;
use App\Models\BoughtLesson;
use App\Models\PromoCode;
use App\Models\LearnerLevelPayment;
use App\Models\SubscriptionTypeLevel;
use App\Models\Conference;
use App\Models\B2cConference;
use App\Models\B2cConferenceLevel;
use App\Models\B2cConferenceMember;
use App\Models\Language;
use Carbon\Carbon;
use DB;

use App\Services\SchoolService;

class CourseService
{

    protected $schoolService;

    public function __construct(SchoolService $schoolService)
    {
        $this->schoolService = $schoolService;
    }

    public function getCourses($request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $courses = Course::leftJoin('courses_lang', 'courses.course_id', '=', 'courses_lang.course_id')
        ->leftJoin('schools as course_school', 'course_school.school_id', '=', 'courses.school_id')
        // Курсы платформы и своей школы (\App\Services\CourseAccess)
        ->where(fn ($q) => app(\App\Services\CourseAccess::class)->scopeVisible($q, auth('sanctum')->user()))
        ->where('courses.show_status_id', '=', 1)
        ->where('courses_lang.lang_id', '=', $language->lang_id)
        ->select(
            'courses.course_id',
            'courses.course_name_slug',
            'courses.course_poster_file',
            'courses.school_id',
            'course_school.school_name',
            'courses.target_lang',
            'courses.is_published',
            'courses_lang.course_name'
        )
        ->distinct()
        ->orderBy('courses.course_id', 'asc')
        ->get();

        // Можно ли пользователю менять курс (кнопки «Редактировать» и т.п.)
        $access = app(CourseAccess::class);
        $viewer = auth('sanctum')->user();
        foreach ($courses as $item) {
            $item->can_edit = $access->canEdit($viewer, $item);
        }

        // Ученику: уровень, над которым он работал последним, и его прогресс
        $user = auth('sanctum')->user();
        if ($user) {
            foreach ($courses as $course) {
                $last = LessonProgress::leftJoin('lessons', 'lesson_progress.lesson_id', '=', 'lessons.lesson_id')
                    ->leftJoin('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
                    ->leftJoin('course_levels', 'course_sections.level_id', '=', 'course_levels.level_id')
                    ->where('lesson_progress.learner_id', $user->user_id)
                    ->where('course_levels.course_id', $course->course_id)
                    ->orderBy('lesson_progress.updated_at', 'desc')
                    ->value('course_levels.level_id');

                if ($last) {
                    $course->current_level = [
                        'level_name' => DB::table('course_levels_lang')
                            ->where('level_id', $last)
                            ->where('lang_id', $language->lang_id)
                            ->value('level_name'),
                        'completed_percent' => round($this->levelCompletedPercent($last, $user->user_id)),
                    ];
                }
            }
        }

        return $courses;
    }

    public function getCourse($course_slug, $language_id){
        $course = Course::leftJoin('courses_lang', 'courses.course_id', '=', 'courses_lang.course_id')
        ->leftJoin('schools as course_school', 'course_school.school_id', '=', 'courses.school_id')
        // Курсы платформы и своей школы (\App\Services\CourseAccess)
        ->where(fn ($q) => app(\App\Services\CourseAccess::class)->scopeVisible($q, auth('sanctum')->user()))
        ->where('courses.course_name_slug', '=', $course_slug)
        ->where('courses.show_status_id', '=', 1)
        ->where('courses_lang.lang_id', '=', $language_id)
        ->select(
            'courses.course_id',
            'courses.course_name_slug',
            'courses.course_poster_file',
            'courses.school_id',
            'course_school.school_name',
            'courses.target_lang',
            'courses.is_published',
            'courses_lang.course_name',
            'courses_lang.course_description'
        )
        ->first();

        if ($course) {
            $course->can_edit = app(CourseAccess::class)->canEdit(auth('sanctum')->user(), $course);
        }

        if (!$course) {
            return response()->json(['error' => 'Course not found'], 404);
        }

        return $course;
    }

    public function getCourseLevels($course_id, $language_id){
        $levels = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
        ->leftJoin('courses', 'course_levels.course_id', '=', 'courses.course_id')
        ->where('course_levels.course_id', '=', $course_id)
        ->where('course_levels_lang.lang_id', '=', $language_id)
        ->select(
            'course_levels.level_id',
            'course_levels.level_slug',
            'course_levels.is_available_always',
            'course_levels_lang.level_name',
            'course_levels_lang.level_description',
            'courses.course_name_slug',
            'courses.course_poster_file'
        )
        ->distinct()
        ->orderBy('course_levels.level_id', 'asc')
        ->get();

        return $levels;
    }

    public function getCourseLevel($course_id, $level_slug, $language_id){
        $level = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
        ->leftJoin('courses', 'course_levels.course_id', '=', 'courses.course_id')
        ->where('course_levels.course_id', '=', $course_id)
        ->where('course_levels.level_slug', '=', $level_slug)
        ->where('course_levels_lang.lang_id', '=', $language_id)
        ->select(
            'course_levels.level_id',
            'course_levels.level_slug',
            'course_levels.is_available_always',
            'course_levels_lang.level_name',
            'course_levels_lang.level_description',
            'courses.course_name_slug',
            'courses.course_poster_file'
        )
        ->first();

        if (!isset($level)) {
            return response()->json(['error' => 'Level not found'], 404);
        }

        $subscription_types = SubscriptionTypeLevel::where('level_id', $level->level_id)
        ->where('status_type_id', 1)
        ->orderBy('price', 'asc')
        ->get();

        $level->subscription_types = $subscription_types;

        // Получаем текущего аутентифицированного пользователя
        $auth_user = auth()->user();

        $isOnlyLearner = $auth_user->hasOnlyRoles(['learner']);

        if($this->schoolService->isAiSchoolDomain($auth_user->school_id) && $isOnlyLearner){
            // 1. Ищем строго АКТИВНУЮ оплату
            $learnerPayment = LearnerLevelPayment::where('iniciator_id', $auth_user->user_id)
                ->where('level_id', $level->level_id)
                ->where('is_paid', 1)
                ->where('subscription_expiration_at', '>=', now())
                ->latest('level_payment_id')
                ->first();

            // 2. Ищем действующий промокод (добавь проверку на уровень, если она есть в БД!)
            $promoCode = PromoCode::where('user_id', $auth_user->user_id)
                ->where(function($query) {
                    $query->whereNull('expiration_at') // Промокод бессрочный
                        ->orWhere('expiration_at', '>', now()); // Или еще не истек
                })
                ->first();

            // 3. Определяем, есть ли хоть какой-то доступ
            $hasAccess = isset($learnerPayment) || isset($promoCode);

            if ($hasAccess) {
                // Доступ есть! Помечаем для фронтенда, что уровень сейчас активен
                $level->is_available_always = 1;
                $level->has_expired = 0;
            } else {
                // Доступа нет. Но мы можем найти САМУЮ ПОСЛЕДНЮЮ (даже истекшую) оплату, чтобы показать инфо о том, когда она закончилась
                $expiredPayment = LearnerLevelPayment::where('iniciator_id', $auth_user->user_id)
                    ->where('level_id', $level->level_id)
                    ->where('is_paid', 1)
                    ->latest('level_payment_id')
                    ->first();

                if(isset($expiredPayment)){
                    $level->is_available_always = 0;
                    $level->has_expired = 1;
                    // Если когда-то была оплата — выводим её дату, иначе null
                    $level->expiration_at = $expiredPayment ? $expiredPayment->subscription_expiration_at : null;
                }
            }
        }

        return $level;
    }

    public function getLevelSections($level_id){
        $sections = CourseSection::where('level_id', '=', $level_id)
        ->select(
            'section_id',
            'section_name',
            'sort_num'
        )
        ->orderBy('sort_num', 'asc')
        ->get();

        return $sections;
    }

    public function levelAvailableStatus($level, $user){
        
        $available_status = new \stdClass();

        if($level->is_available_always === 1){
            $available_status->is_available = true;
            $available_status->is_available_always = true;
        }
        else{

            $isOnlyLearner = $user->hasOnlyRoles(['learner']);

            if(!$isOnlyLearner){
                $available_status->is_learner = false;
                $available_status->is_available = true;
            }
            else{
                $available_status->is_learner = true;

                if($this->schoolService->isAiSchoolDomain($user->school_id)){
                    $available_status->is_available = true;
                }
                else{
                    $group_member = CourseLevel::leftJoin('groups', 'groups.level_id', '=', 'course_levels.level_id')
                    ->leftJoin('group_members', 'group_members.group_id', '=', 'groups.group_id')
                    ->where('course_levels.level_id', '=', $level->level_id)
                    ->where('group_members.member_id', '=', $user->user_id)
                    ->where('group_members.status_type_id', '=', 1)
                    ->first();

                    if(isset($group_member)){
                        $available_status->is_available = true;
                    }
                    else{
                        $available_status->is_available = false;
                    }
                };
            }
        }

        return $available_status;
    }

    public function lessonIsBoughtStatus($lesson_id, $learner_id){
        
        $status = new \stdClass();

        $bought_lesson = BoughtLesson::where('lesson_id', '=', $lesson_id)
        ->where('learner_id', '=', $learner_id)
        ->first();

        if(isset($bought_lesson)){
            if($bought_lesson->is_free === 1){
                $status->is_free = true;  
            }
            else{
                $status->is_free = false;  
            }

            $status->is_bought = true;
        }
        else{
            $status->is_bought = false;
        }

        return $status;
    }

    public function lessonAvailableStatus($lesson, $is_available_always, $section_sort_num){
        // Получаем текущего аутентифицированного пользователя
        $auth_user = auth()->user();

        $available_status = new \stdClass();

        $isOnlyLearner = $auth_user->hasOnlyRoles(['learner']);

        if(!$isOnlyLearner){
            $available_status->is_available = true;
        }
        else{
            if($is_available_always === 1){
                $available_status->is_available = true;
                $available_status->is_available_always = true;
            }
            else{
                if($this->schoolService->isAiSchoolDomain($auth_user->school_id)){
                    if($section_sort_num === 1 && $lesson->sort_num === 1){
                        $available_status->is_available = true;
                        $available_status->is_available_always = true;
                    }
                    else{
                        $available_status->is_available = false;
                    }
                }
                // Группа ученика начала программу с более позднего урока:
                // уроки до него открыты как пройденные
                elseif($this->lessonBeforeGroupStart($lesson, $section_sort_num, $auth_user->user_id)){
                    $available_status->is_available = true;
                    $available_status->before_group_start = true;
                }
                else{
                    $conferenceLesson = Lesson::leftJoin('types_of_lessons', 'lessons.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
                    ->where('lessons.section_id', '=', $lesson->section_id)
                    ->where('lessons.sort_num', '<=', $lesson->sort_num)
                    ->whereIn('types_of_lessons.lesson_type_slug', ['conference', 'file_test'])
                    ->orderBy('lessons.sort_num', 'desc')
                    ->first();

                    if(isset($conferenceLesson)){
                        $conference = Conference::leftJoin('groups', 'conferences.group_id', '=', 'groups.group_id')
                        ->leftJoin('group_members', 'groups.group_id', '=', 'group_members.group_id')
                        ->select(
                            'conferences.conference_id'
                        )
                        ->where('conferences.start_time', '<=', now())
                        ->where('conferences.lesson_id', '=', $conferenceLesson->lesson_id)
                        ->where('group_members.member_id', '=', $auth_user->user_id)
                        ->where('group_members.status_type_id', '=', 1)
                        ->first();

                        if(isset($conference)){
                            $available_status->is_available = true;
                        }
                        else{
                            $available_status->is_available = false;

                            // Когда откроется: ближайший урок с учителем по этой
                            // теме у группы ученика
                            $opensAt = Conference::leftJoin('group_members', 'conferences.group_id', '=', 'group_members.group_id')
                                ->where('conferences.lesson_id', '=', $conferenceLesson->lesson_id)
                                ->where('group_members.member_id', '=', $auth_user->user_id)
                                ->where('group_members.status_type_id', '=', 1)
                                ->where('conferences.start_time', '>', now())
                                ->orderBy('conferences.start_time', 'asc')
                                ->value('conferences.start_time');

                            $available_status->opens_at = $opensAt ? Carbon::parse($opensAt)->toIso8601String() : null;
                        }

                        if($lesson->lesson_type_slug === 'conference' || $lesson->lesson_type_slug === 'file_test'){
                            $available_status->is_bought_status = $this->lessonIsBoughtStatus($lesson->lesson_id, $auth_user->user_id);
                        }
                    }
                    else{
                        $available_status->is_available = true;
                    }
                }    
            }
        }

        $available_status->is_only_learner = $isOnlyLearner;

        return $available_status;
    }

    public function levelIsBoughtStatus($uuid, $user_id)
    {
        // 1. Ищем конференцию
        $conference = B2cConference::where('uuid', $uuid)->firstOrFail();

        if($conference->is_free === 1){

            $member_conferences = B2cConferenceMember::leftJoin('b2c_conferences', 'b2c_conference_members.conference_id', '=', 'b2c_conferences.conference_id')
            ->where('b2c_conference_members.member_id', '=', $user_id)
            ->where('b2c_conferences.is_free', '=', 1)
            ->count();

            $user = User::findOrFail($user_id);

            $conference->conferences_remain = $user->free_club_lessons_count - $member_conferences;

            return $conference;
        }
        
        $levels = $conference->levels()
            ->select('course_levels.level_id', 'course_levels.is_available_always')
            ->get();

        foreach ($levels as $level) {
            if ((int)$level->is_available_always === 1) {
                return $conference; // <-- Возвращаем объект конференции вместо true
            }

            $learnerPayment = LearnerLevelPayment::where('iniciator_id', $user_id)
                ->where('level_id', $level->level_id)
                ->where('subscription_expiration_at', '>=', now()) // База данных сама проверит актуальность дат
                ->latest('level_payment_id')
                ->where('is_paid', 1)
                ->first();

            if ($learnerPayment) {
                $conference->level_payment_id = $learnerPayment->level_payment_id;
                $conference->conferences_remain = $learnerPayment->conferences_remain;
                return $conference; // <-- Возвращаем объект конференции вместо true
            }
        }

        return null;
    }

    /**
     * Все уроки уровня по порядку: раздел за разделом, урок за уроком.
     * Черновики не входят: по этой последовательности строится расписание
     * групп, открываются уроки и считается прогресс
     */
    public function levelLessonSequence($level_id)
    {
        return Lesson::leftJoin('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
            ->leftJoin('types_of_lessons', 'lessons.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
            ->where('course_sections.level_id', '=', $level_id)
            ->forLearners()
            ->select(
                'lessons.lesson_id',
                'lessons.section_id',
                'lessons.sort_num',
                'lessons.lesson_name',
                'types_of_lessons.lesson_type_slug',
                'course_sections.sort_num as section_sort_num'
            )
            ->orderBy('course_sections.sort_num', 'asc')
            ->orderBy('lessons.sort_num', 'asc')
            ->get();
    }

    /**
     * id уроков уровня по порядку, начиная со стартового урока группы.
     * Без стартового урока (или если его нет в уровне) — все уроки уровня
     */
    public function levelLessonIdsFrom($level_id, $start_lesson_id = null): array
    {
        $ids = $this->levelLessonSequence($level_id)
            ->pluck('lesson_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if (!$start_lesson_id) {
            return $ids;
        }

        $index = array_search((int) $start_lesson_id, $ids, true);

        return $index === false ? $ids : array_slice($ids, $index);
    }

    /**
     * Урок идёт раньше стартового урока одной из активных групп ученика на этом
     * уровне: в расписание группы он не попал, ученику открыт как пройденный
     */
    protected function lessonBeforeGroupStart($lesson, $section_sort_num, $user_id): bool
    {
        $levelId = CourseSection::where('section_id', $lesson->section_id)->value('level_id');

        return DB::table('group_members')
            ->join('groups', 'groups.group_id', '=', 'group_members.group_id')
            ->join('lessons as start_lesson', 'start_lesson.lesson_id', '=', 'groups.start_lesson_id')
            ->join('course_sections as start_section', 'start_section.section_id', '=', 'start_lesson.section_id')
            ->where('group_members.member_id', $user_id)
            ->where('group_members.status_type_id', 1)
            ->where('groups.level_id', $levelId)
            ->where('start_section.level_id', $levelId)
            ->where(function ($q) use ($section_sort_num, $lesson) {
                $q->where('start_section.sort_num', '>', (int) $section_sort_num)
                    ->orWhere(function ($q) use ($section_sort_num, $lesson) {
                        $q->where('start_section.sort_num', '=', (int) $section_sort_num)
                            ->where('start_lesson.sort_num', '>', (int) $lesson->sort_num);
                    });
            })
            ->exists();
    }

    /** Краткие сведения об уроке для ссылки: доступен ли и когда откроется */
    public function lessonLinkInfo($lesson, $is_available_always): array
    {
        $status = $this->lessonAvailableStatus($lesson, $is_available_always, $lesson->section_sort_num);

        return [
            'lesson_id' => $lesson->lesson_id,
            'section_id' => $lesson->section_id,
            'lesson_name' => $lesson->lesson_name,
            'is_available' => $status->is_available === true,
            'opens_at' => $status->opens_at ?? null,
        ];
    }

    /** Предыдущий и следующий урок в пределах уровня (через границы разделов) */
    public function lessonNeighbors($lesson_id, $level): array
    {
        $sequence = $this->levelLessonSequence($level->level_id)->values();
        $index = $sequence->search(function ($item) use ($lesson_id) {
            return (int) $item->lesson_id === (int) $lesson_id;
        });

        if ($index === false) {
            return ['prev' => null, 'next' => null];
        }

        $prev = $index > 0 ? $sequence[$index - 1] : null;
        $next = $index < $sequence->count() - 1 ? $sequence[$index + 1] : null;

        return [
            'prev' => $prev ? $this->lessonLinkInfo($prev, $level->is_available_always) : null,
            'next' => $next ? $this->lessonLinkInfo($next, $level->is_available_always) : null,
        ];
    }

    /**
     * Прогресс уровня так же, как на странице уровня: среднее по разделам,
     * раздел — среднее по его урокам. Два запроса вместо цикла по урокам
     */
    public function levelCompletedPercent($level_id, $user_id): float
    {
        $lessons = Lesson::leftJoin('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
            ->where('course_sections.level_id', '=', $level_id)
            ->forLearners()
            ->select('lessons.lesson_id', 'lessons.section_id')
            ->get();

        $sectionIds = CourseSection::where('level_id', $level_id)->pluck('section_id');
        if ($sectionIds->isEmpty()) {
            return 0;
        }

        $progress = LessonProgress::where('learner_id', $user_id)
            ->whereIn('lesson_id', $lessons->pluck('lesson_id'))
            ->pluck('progress', 'lesson_id');

        $total = 0;
        foreach ($sectionIds as $sectionId) {
            $sectionLessons = $lessons->where('section_id', $sectionId);
            if ($sectionLessons->count() === 0) {
                continue;
            }
            $sum = $sectionLessons->sum(function ($l) use ($progress) {
                return (float) ($progress[$l->lesson_id] ?? 0);
            });
            $total += $sum / $sectionLessons->count();
        }

        return $total / $sectionIds->count();
    }

    /**
     * Уроки раздела. Черновики и скрытые — только тем, кто может редактировать
     * курс (их видит методист, ученики и учителя — нет)
     */
    public function getLessons($section_id, $language_id){
        $lessons = Lesson::leftJoin('types_of_lessons', 'lessons.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
        ->leftJoin('types_of_lessons_lang', 'types_of_lessons.lesson_type_id', '=', 'types_of_lessons_lang.lesson_type_id')
        ->where('lessons.section_id', '=', $section_id)
        ->where('types_of_lessons_lang.lang_id', '=', $language_id)
        ->when(!$this->canEditSection($section_id), fn ($q) => $q->forLearners())
        ->select(
            'lessons.lesson_id',
            'lessons.section_id',
            'lessons.sort_num',
            'lessons.lesson_name',
            'lessons.lesson_description',
            'lessons.is_draft',
            'lessons.show_status_id',
            'types_of_lessons.lesson_type_id',
            'types_of_lessons.lesson_type_slug',
            'types_of_lessons_lang.lesson_type_name'
        )
        ->distinct()
        ->orderBy('lessons.sort_num', 'asc')
        ->get();

        // Редактору: в будущем расписании скольких групп стоит урок —
        // окно настроек урока предупреждает, что расписание пересчитается
        if ($this->canEditSection($section_id) && $lessons->isNotEmpty()) {
            $scheduled = DB::table('conferences')
                ->whereIn('lesson_id', $lessons->pluck('lesson_id'))
                ->where('forced', 0)
                ->where('start_time', '>', now())
                ->groupBy('lesson_id')
                ->select('lesson_id', DB::raw('count(distinct group_id) as groups_count'))
                ->pluck('groups_count', 'lesson_id');

            $lessons->each(function ($lesson) use ($scheduled) {
                $lesson->scheduled_groups = (int) ($scheduled[$lesson->lesson_id] ?? 0);
            });
        }

        return $lessons;
    }

    /** Может ли текущий пользователь редактировать курс раздела (запоминается на запрос) */
    protected $canEditSections = [];

    public function canEditSection($section_id): bool
    {
        if (!array_key_exists($section_id, $this->canEditSections)) {
            $courseId = DB::table('course_sections')
                ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
                ->where('course_sections.section_id', $section_id)
                ->value('course_levels.course_id');
            $course = $courseId ? Course::find($courseId) : null;
            $user = auth('sanctum')->user();

            $this->canEditSections[$section_id] = $course && $user
                && app(\App\Services\CourseAccess::class)->canEdit($user, $course);
        }

        return $this->canEditSections[$section_id];
    }

    public function getLessonMaterials($lesson_id, $language){
        $lesson_materials = LessonMaterial::leftJoin('files', 'lesson_materials.file_id', '=', 'files.file_id')
        ->leftJoin('types_of_materials as file_types', 'files.material_type_id', '=', 'file_types.material_type_id')
        ->leftJoin('types_of_materials_lang as file_types_lang', function ($join) use ($language) {
            $join->on('file_types.material_type_id', '=', 'file_types_lang.material_type_id')
                 ->where('file_types_lang.lang_id', '=', $language->lang_id);
        })
        ->leftJoin('blocks', 'lesson_materials.block_id', '=', 'blocks.block_id')
        ->leftJoin('types_of_materials as block_types', 'blocks.material_type_id', '=', 'block_types.material_type_id')
        ->leftJoin('types_of_materials_lang as block_types_lang', function ($join) use ($language) {
            $join->on('block_types.material_type_id', '=', 'block_types_lang.material_type_id')
                 ->where('block_types_lang.lang_id', '=', $language->lang_id);
        })
        ->select(
            'lesson_materials.lesson_material_id',
            'lesson_materials.annotation',
            'files.target',
            'blocks.content',
            'blocks.options',
            'file_types.material_type_slug as file_material_type_slug',
            'file_types_lang.material_type_name as file_material_type_name',
            'file_types.material_type_category as file_material_type_category',
            'file_types.icon as file_icon',
            'block_types.material_type_slug as block_material_type_slug',
            'block_types_lang.material_type_name as block_material_type_name',
            'block_types.material_type_category as block_material_type_category',
            'block_types.icon as block_icon',
            'lesson_materials.sort_num'
        )
        ->where('lesson_materials.lesson_id', '=', $lesson_id)
        ->orderBy('lesson_materials.sort_num', 'asc')
        ->groupBy(
            'lesson_materials.lesson_material_id', 
            'lesson_materials.annotation',
            'files.target',
            'blocks.content',
            'blocks.options',
            'file_material_type_slug',
            'file_material_type_name',
            'file_material_type_category',
            'file_icon',
            'block_material_type_slug',
            'block_material_type_name',
            'block_material_type_category',
            'block_icon',
            'lesson_materials.sort_num'
        ) // Группировка по ID материала
        ->get();

        return $lesson_materials;
    }
}
?>