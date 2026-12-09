<?php
namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\CourseLevel;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\LessonType;
use App\Models\MaterialType;
use App\Models\LessonMaterial;
use App\Models\LessonProgress;
use App\Models\Task;
use App\Models\Language;
use App\Models\MediaFile;
use App\Models\Block;
use App\Models\UploadConfiguration;
use App\Models\User;
use App\Models\School;
use App\Models\PromoCode;

use Mail;
use App\Mail\CourseRequestMail;

use Illuminate\Http\Request;
use Validator;
use DB;
use File;
use Image;
use Storage;
use Auth;
use Log;
use Carbon\Carbon;

use App\Services\CourseService;
use App\Services\TaskService;
use App\Services\UploadFileService;
use App\Services\SchoolService;

class CourseController extends Controller
{
    protected $courseService;
    protected $taskService;
    protected $uploadFileService;
    protected $schoolService;

    public function __construct(Request $request, CourseService $courseService, TaskService $taskService, UploadFileService $uploadFileService, SchoolService $schoolService)
    {
        $this->courseService = $courseService;
        $this->taskService = $taskService;
        $this->uploadFileService = $uploadFileService;
        $this->schoolService = $schoolService;
        app()->setLocale($request->header('Accept-Language'));
    }

    public function get_courses(Request $request)
    {
        $courses = $this->courseService->getCourses($request);

        return response()->json($courses, 200);
    }

    public function get_levels(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $course = $this->courseService->getCourse($request->course_slug, $language->lang_id);

        // Курса нет / не виден (публичный get_levels_index идёт без course_access)
        if (!$course || $course instanceof \Illuminate\Http\JsonResponse) {
            return response()->json(['message' => 'Course not found'], 404);
        }
        $access = app(\App\Services\CourseAccess::class);
        if (!$access->canView(auth('sanctum')->user(), $access->findCourse($course->course_id))) {
            return response()->json(['message' => 'Course not found'], 404);
        }

        $levels = $this->courseService->getCourseLevels($course->course_id, $language->lang_id);

        if(Auth::check()){
            $auth_user = auth()->user();

            foreach ($levels as $key => $level) {
                
                $level->available_status = $this->courseService->levelAvailableStatus($level, $auth_user);
                
                $sections = $this->courseService->getLevelSections($level->level_id);

                $levelCompletedPercent = 0;

                foreach ($sections as $s => $section) {
                    $sectionCompletedPercent = 0;

                    $lessons = $this->courseService->getLessons($section->section_id, $language->lang_id);
                    foreach ($lessons as $l => $lesson) {
                        $lesson_progress = LessonProgress::where('lesson_id', $lesson->lesson_id)
                        ->where('learner_id', $auth_user->user_id)
                        ->first();

                        if(isset($lesson_progress)){
                            $sectionCompletedPercent += $lesson_progress->progress;
                        }
                    }

                    $section->lessons = $lessons;
                    $section->completed_percent = count($lessons) > 0
                        ? $sectionCompletedPercent / count($lessons)
                        : 0;

                    // 👇 добавляем в общий процент уровня
                    $levelCompletedPercent += $section->completed_percent;
                }

                // 👇 итоговый процент по уровню
                $level->completed_percent = count($sections) > 0
                ? $levelCompletedPercent / count($sections)
                : 0;

                // Для карточки уровня: сколько в нём разделов и уроков
                $level->sections_count = count($sections);
                $level->lessons_count = $sections->sum(function ($section) {
                    return count($section->lessons);
                });
            }
        }

        $levels = $levels
        ->sortByDesc('is_available_always')
        ->sortByDesc('completed_percent') // сначала сортируем по проценту
        ->sortByDesc('available_status.is_available')      // потом по доступности (она будет приоритетнее)
        ->values();

        $data = new \stdClass();
        $data->course = $course;
        $data->levels = $levels;
        
        return response()->json($data, 200);
    }

    public function get_level(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $auth_user = auth()->user();

        $course = $this->courseService->getCourse($request->course_slug, $language->lang_id);

        $levelCompletedPercent = 0;

        $level = $this->courseService->getCourseLevel($course->course_id, $request->level_slug, $language->lang_id);

        $level->available_status= $this->courseService->levelAvailableStatus($level, $auth_user);
        
        $sections = $this->courseService->getLevelSections($level->level_id);

        foreach ($sections as $s => $section) {

            $sectionCompletedPercent = 0;

            $lessons = $this->courseService->getLessons($section->section_id, $language->lang_id);

            foreach ($lessons as $l => $lesson) {
                $lesson_progress = LessonProgress::where('lesson_id', $lesson->lesson_id)
                ->where('learner_id', $auth_user->user_id)
                ->first();

                if(isset($lesson_progress)){
                    $sectionCompletedPercent += $lesson_progress->progress;
                }

                // Для «Продолжить»: прогресс урока и порядок раздела
                $lesson->progress = isset($lesson_progress) ? (float) $lesson_progress->progress : 0;
                $lesson->section_sort_num = $section->sort_num;

                $lesson_materials = LessonMaterial::where('lesson_id', '=', $lesson->lesson_id)
                ->get();

                $lesson->materials = $lesson_materials;
            }

            $section->lessons = $lessons;
            $section->completed_percent = count($lessons) > 0
                ? $sectionCompletedPercent / count($lessons)
                : 0;

            // 👇 добавляем в общий процент уровня
            $levelCompletedPercent += $section->completed_percent;
        }

        // 👇 итоговый процент по уровню
        $level->completed_percent = count($sections) > 0
        ? $levelCompletedPercent / count($sections)
        : 0;

        // «Продолжить» ведёт сразу в первый незавершённый урок уровня
        $next_lesson = null;
        foreach ($sections as $section) {
            foreach ($section->lessons as $lesson) {
                if ($lesson->progress < 100) {
                    $next_lesson = $this->courseService->lessonLinkInfo($lesson, $level->is_available_always);
                    break 2;
                }
            }
        }

        $data = new \stdClass();
        $data->course = $course;
        $data->level = $level;
        $data->sections = $sections;
        $data->next_lesson = $next_lesson;

        return response()->json($data, 200);
    }

    public function get_section(Request $request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $auth_user = auth()->user();

        $data = new \stdClass();

        $course = $this->courseService->getCourse($request->course_slug, $language->lang_id);

        $level = $this->courseService->getCourseLevel($course->course_id, $request->level_slug, $language->lang_id);

        $level->available_status= $this->courseService->levelAvailableStatus($level, $auth_user);
        
        $section = CourseSection::where('section_id', '=', $request->section_id)
        ->where('level_id', '=', $level->level_id)
        ->first();

        if (!$section) {
            return response()->json(['error' => 'Section not found'], 404);
        }

        $sectionCompletedPercent = 0;

        $lessons = $this->courseService->getLessons($section->section_id, $language->lang_id);

        foreach ($lessons as $l => $lesson) {
            $lesson->available_status = $this->courseService->lessonAvailableStatus($lesson, $level->is_available_always, $section->sort_num);

            $lesson_progress = LessonProgress::where('lesson_id', $lesson->lesson_id)
                ->where('learner_id', $auth_user->user_id)
                ->first();

            if(isset($lesson_progress)){
                $sectionCompletedPercent += $lesson_progress->progress;
            }
            
            $lesson->tasks = $this->taskService->getLessonTasksProgress($lesson->lesson_id);

            $completedTasksCount = 0;
            $completedTasksPercent = 0;

            foreach ($lesson->tasks as $key => $task) {
                $completedTasksCount++;
                $completedTasksPercent += $task->task_progress;
            }

            $lesson->completed_tasks_count = $completedTasksCount;
            $lesson->completed_tasks_percent = count($lesson->tasks) > 0
                ? $completedTasksPercent / count($lesson->tasks)
                : 0;
            

            $lesson_materials = LessonMaterial::where('lesson_id', '=', $lesson->lesson_id)
            ->get();

            $lesson->materials = $lesson_materials;
        }

        $section->lessons = $lessons;
        $section->completed_percent = count($lessons) > 0
            ? $sectionCompletedPercent / count($lessons)
            : 0;

        
        $data->course = $course;
        $data->level = $level;
        $data->section = $section;
        
        return response()->json($data, 200);
    }

    public function get_lesson(Request $request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $data = new \stdClass();

        // Получаем текущего аутентифицированного пользователя
        $auth_user = auth()->user();

        $isOnlyLearner = $auth_user->hasOnlyRoles(['learner']);

        $course = $this->courseService->getCourse($request->course_slug, $language->lang_id);

        $data->course = $course;

        $level = $this->courseService->getCourseLevel($course->course_id, $request->level_slug, $language->lang_id);

        $level->available_status= $this->courseService->levelAvailableStatus($level, $auth_user);
        
        $data->level = $level;

        $section = CourseSection::where('section_id', '=', $request->section_id)
        ->where('level_id', '=', $level->level_id)
        ->first();

        if (!$section) {
            return response()->json(['error' => 'Section not found'], 404);
        }

        $data->section = $section;

        $lesson = Lesson::leftJoin('types_of_lessons', 'lessons.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
        ->leftJoin('types_of_lessons_lang', function ($join) use ($language) {
            $join->on('types_of_lessons_lang.lesson_type_id', '=', 'types_of_lessons.lesson_type_id')
                ->where('types_of_lessons_lang.lang_id', '=', $language->lang_id);
        })
        ->leftJoin('course_sections', 'lessons.section_id', '=', 'course_sections.section_id')
        ->leftJoin('course_levels', 'course_sections.level_id', '=', 'course_levels.level_id')
        ->where('course_levels.level_id', '=', $level->level_id)
        ->where('lessons.lesson_id', '=', $request->lesson_id)
        ->select(
            'lessons.lesson_id',
            'lessons.section_id',
            'course_sections.section_name',
            'lessons.sort_num',
            'lessons.lesson_name',
            'lessons.lesson_description',
            'lessons.is_draft',
            'lessons.show_status_id',
            'types_of_lessons.lesson_type_slug',
            // Тип урока показывается в шапке, но раньше не отдавался
            'types_of_lessons_lang.lesson_type_name'
        )
        ->first();

        // Черновик и скрытый урок видят только те, кто редактирует курс
        if (!$lesson || (!$lesson->visibleForLearners() && !$this->courseService->canEditSection($lesson->section_id))) {
            return response()->json(['error' => 'Lesson not found'], 404);
        }

        $lesson->available_status = $this->courseService->lessonAvailableStatus($lesson, $level->is_available_always, $section->sort_num);

        $lesson->materials = $this->courseService->getLessonMaterials($lesson->lesson_id, $language);

        $data->lesson = $lesson;

        // Соседние уроки уровня — кнопки «Предыдущий / Следующий урок»
        $data->neighbors = $this->courseService->lessonNeighbors($lesson->lesson_id, $level);
        
        return response()->json($data, 200);
    }

    public function get_material_types(Request $request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $all_material_types = MaterialType::leftJoin('types_of_materials_lang', 'types_of_materials.material_type_id', '=', 'types_of_materials_lang.material_type_id')
        ->select(
            'types_of_materials.material_type_id',
            'types_of_materials.material_type_slug',
            'types_of_materials.material_type_category',
            'types_of_materials.icon',
            'types_of_materials_lang.material_type_name'
        )
        ->where('types_of_materials.show_status_id', '=', 1)
        ->where('types_of_materials_lang.lang_id', '=', $language->lang_id)
        ->distinct()
        ->orderBy('types_of_materials.material_type_id', 'asc');

        if($request->material_type_category == 'file'){
            $all_material_types->where('types_of_materials.material_type_category', '=', 'file');
        }

        $all_material_types = $all_material_types->get();

        return response()->json($all_material_types, 200);
    }

    public function get_lesson_types(Request $request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $lesson_types = LessonType::leftJoin('types_of_lessons_lang', 'types_of_lessons.lesson_type_id', '=', 'types_of_lessons_lang.lesson_type_id')
        ->where('types_of_lessons_lang.lang_id', '=', $language->lang_id)
        ->select(
            'types_of_lessons.lesson_type_id',
            'types_of_lessons_lang.lesson_type_name'
        )
        ->distinct()
        ->get();

        return response()->json($lesson_types, 200);
    }

    public function add_section(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        // Валидация входных данных
        $validator = Validator::make($request->all(), [
            'section_name' => 'required|string|between:2,100'
        ]);
    
        $course = $this->courseService->getCourse($request->course_slug, $language->lang_id);
    
        $level = $this->courseService->getCourseLevel($course->course_id, $request->level_slug, $language->lang_id);
    
        $validator->after(function ($validator) use ($request, $level) {
            $existingSection = CourseSection::where('section_name', '=', $request->section_name)
                ->where('level_id', $level->level_id)
                ->first();
    
            if ($existingSection) {
                $validator->errors()->add('section_name', trans('auth.section_already_exists'));
            }
        });
    
        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $maxSort = CourseSection::where('level_id', $level->level_id)
        ->max('sort_num');
    
        // Создание нового раздела
        $new_section = new CourseSection();
        $new_section->section_name = $request->section_name;
        $new_section->level_id = $level->level_id;
        $new_section->sort_num = $maxSort ? $maxSort + 1 : 1;
        $new_section->save();
    
        return response()->json($new_section, 200);
    }

    public function add_lesson(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();
        
        // Валидация входных данных
        $validator = Validator::make($request->all(), [
            'lesson_name' => 'required|string|between:2,100',
            'lesson_description' => 'required|string|between:2,100',
            'lesson_type_id'=> 'required|numeric'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }
    
        $course = $this->courseService->getCourse($request->course_slug, $language->lang_id);
    
        $level = $this->courseService->getCourseLevel($course->course_id, $request->level_slug, $language->lang_id);

        $section = CourseSection::where('section_id', '=', $request->section_id)
        ->where('level_id', '=', $level->level_id)
        ->first();

        if (!$section) {
            return response()->json(['error' => 'Section not found'], 404);
        }

        $maxSort = Lesson::where('section_id', $section->section_id)
        ->max('sort_num');

        // Создание нового урока
        $new_lesson = new Lesson();
        $new_lesson->lesson_name = $request->lesson_name;
        $new_lesson->lesson_description = $request->lesson_description;
        $new_lesson->section_id = $section->section_id;
        $new_lesson->lesson_type_id = $request->lesson_type_id;
        $new_lesson->sort_num = $maxSort ? $maxSort + 1 : 1;
        $new_lesson->save();

        return response()->json($new_lesson, 200);
    }
    
    /** Опубликовать урок-черновик: он появляется у учеников и в расписании */
    public function publish_lesson(Request $request)
    {
        $lesson = Lesson::findOrFail($request->lesson_id);
        $lesson->is_draft = false;
        $lesson->save();

        return response()->json(['is_draft' => false], 200);
    }

    /** Изменить урок: название, описание, тип, черновик, видимость для учеников */
    public function update_lesson(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'lesson_name' => 'required|string|between:2,100',
            'lesson_description' => 'required|string|between:2,100',
            'lesson_type_id' => 'required|exists:types_of_lessons,lesson_type_id',
            'is_draft' => 'required|boolean',
            'is_hidden' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $lesson = Lesson::findOrFail($request->lesson_id);
        $wasVisible = $lesson->visibleForLearners();
        $lesson->lesson_name = $request->lesson_name;
        $lesson->lesson_description = $request->lesson_description;
        $lesson->lesson_type_id = $request->lesson_type_id;
        $lesson->is_draft = filter_var($request->is_draft, FILTER_VALIDATE_BOOLEAN);
        $lesson->show_status_id = filter_var($request->is_hidden, FILTER_VALIDATE_BOOLEAN) ? Lesson::HIDE : Lesson::SHOW;

        // Урок пропал у учеников / вернулся — правим готовое расписание групп
        $scheduleGroups = DB::transaction(function () use ($lesson, $wasVisible) {
            $lesson->save();
            $conferences = app(\App\Services\ConferenceService::class);
            $isVisible = $lesson->visibleForLearners();

            if ($wasVisible && !$isVisible) {
                return $conferences->removeLessonFromSchedules($lesson->lesson_id);
            }
            if (!$wasVisible && $isVisible) {
                return $conferences->insertLessonIntoSchedules($lesson->lesson_id);
            }

            return 0;
        });

        return response()->json(['lesson' => $lesson, 'schedule_groups' => $scheduleGroups], 200);
    }

    /**
     * Удалить урок — только владелец школы (суперадмин — уроки курсов платформы).
     * Если по уроку уже были занятия или есть результаты учеников, удалять
     * нельзя: каскад снёс бы их историю — такой урок лучше скрыть. Будущие
     * занятия не мешают: урок убирается из расписания групп, как при скрытии
     */
    public function delete_lesson(Request $request)
    {
        $user = auth()->user();
        $lesson = Lesson::findOrFail($request->lesson_id);
        $schoolId = DB::table('course_sections')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->join('courses', 'courses.course_id', '=', 'course_levels.course_id')
            ->where('course_sections.section_id', $lesson->section_id)
            ->value('courses.school_id');

        $allowed = $schoolId
            ? $user->hasRole(['school_owner']) && (int) $user->school_id === (int) $schoolId
            : $user->hasRole(['super_admin']);

        if (!$allowed) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        $id = $lesson->lesson_id;
        $hasLearners = DB::table('lesson_progress')->where('lesson_id', $id)->exists()
            || DB::table('bought_lessons')->where('lesson_id', $id)->exists()
            || DB::table('conferences')->where('lesson_id', $id)
                ->where(fn ($q) => $q->where('start_time', '<=', now())->orWhere('participated', '>', 0))
                ->exists()
            || DB::table('user_quiz_result')->where('lesson_id', $id)->exists()
            || DB::table('completed_tasks')
                ->join('tasks', 'tasks.task_id', '=', 'completed_tasks.task_id')
                ->where('tasks.lesson_id', $id)
                ->exists();

        if ($hasLearners) {
            return response()->json(['reason' => 'has_learners'], 409);
        }

        $scheduleGroups = DB::transaction(function () use ($lesson) {
            $groups = app(\App\Services\ConferenceService::class)->removeLessonFromSchedules($lesson->lesson_id);
            $lesson->delete();

            return $groups;
        });

        return response()->json(['schedule_groups' => $scheduleGroups], 200);
    }

    public function add_material(Request $request)
    {
        $material_type = MaterialType::where('material_type_slug', '=', $request->material_type_slug)
        ->first();

        if (!$material_type) {
            return response()->json(['error' => 'Material type is not found'], 404);
        }

        // Инициализируем массив правил
        $rules = [
            'annotation' => 'required|string|between:2,100',
        ];

        if($material_type->material_type_category == 'file'){
            if($request['upload_lesson_file_create'] == 'true'){
                $rules['lesson_file_name_create'] = 'required';
                
                $upload_config = UploadConfiguration::leftJoin('types_of_materials', 'upload_configuration.material_type_id', '=', 'types_of_materials.material_type_id')
                ->where('types_of_materials.material_type_slug', '=', $material_type->material_type_slug)
                ->select(
                    'upload_configuration.max_file_size_mb',
                    'upload_configuration.mimes'
                )
                ->first();
                
                $rules['lesson_file_create'] = 'required|file|mimes:'.$upload_config->mimes.'|max_mb:'.$upload_config->max_file_size_mb;
            }
            else{
                $rules['lesson_file_from_library_create'] = 'required|numeric';
            }
        }
        elseif($material_type->material_type_category == 'block'){
            if($material_type->material_type_slug == 'text'){
                $rules['lesson_text_create'] = 'required|string|min:8';
            }
            elseif($material_type->material_type_slug == 'table'){
                $rules['lesson_table_create'] = 'required|string|min:3';
                $rules['lesson_table_create_options'] = 'required';
            }
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $materials_count = LessonMaterial::where("lesson_id", $request->lesson_id)->count();

        $new_lesson_material = new LessonMaterial();
        $new_lesson_material->lesson_id = $request->lesson_id;
        $new_lesson_material->annotation = $request->annotation;
        $new_lesson_material->sort_num = $materials_count + 1;

        if($material_type->material_type_category == 'file'){
            if($request['upload_lesson_file_create'] == 'true'){

                $file = $request->file('lesson_file_create');

                if($file){
                    $file_name = $file->hashName();

                    $new_file = new MediaFile();
                    $new_file->file_name = $request['lesson_file_name_create'];
                    $new_file->target = $file_name;

                    if($material_type->material_type_slug === 'video'){
                        $new_file->processing = 1;
                    }

                    $new_file->size = $file->getSize() / 1048576;
                    $new_file->material_type_id = $material_type->material_type_id;
                    $new_file->save();

                    $this->uploadFileService->uploadFile($file, $file_name, $material_type->material_type_slug);
                }
            }
            else{
                $findFile = MediaFile::findOrFail($request['lesson_file_from_library_create']);
            }

            $new_lesson_material->file_id = $request['upload_lesson_file_create'] == 'true' ? $new_file->file_id : $findFile->file_id;
        }
        elseif($material_type->material_type_category == 'block'){
            $new_block = new Block();

            if($material_type->material_type_slug == 'text'){
                $new_block->content = $request->lesson_text_create;
            }
            elseif($material_type->material_type_slug == 'table'){
                $new_block->content = $request->lesson_table_create;
                $new_block->options = $request->lesson_table_create_options;
            }

            $new_block->material_type_id = $material_type->material_type_id;
            $new_block->save();

            $new_lesson_material->block_id = $new_block->block_id;
        }

        $new_lesson_material->save();

        return response()->json($new_lesson_material, 200);
    }

    public function edit_material(Request $request)
    {
        $material_type = MaterialType::where('material_type_slug', '=', $request->material_type_slug)
        ->first();

        if (!$material_type) {
            return response()->json(['error' => 'Material type is not found'], 404);
        }

        // Инициализируем массив правил
        $rules = [
            'annotation' => 'required|string|between:2,100',
        ];

        if($material_type->material_type_category == 'file' && $request->select_other_file == 'true'){
            if($request['upload_lesson_file_edit'] == 'true'){
                $rules['lesson_file_name_edit'] = 'required';
                
                $upload_config = UploadConfiguration::leftJoin('types_of_materials', 'upload_configuration.material_type_id', '=', 'types_of_materials.material_type_id')
                ->where('types_of_materials.material_type_slug', '=', $material_type->material_type_slug)
                ->select(
                    'upload_configuration.max_file_size_mb',
                    'upload_configuration.mimes'
                )
                ->first();
                
                $rules['lesson_file_edit'] = 'required|file|mimes:'.$upload_config->mimes.'|max_mb:'.$upload_config->max_file_size_mb;
            }
            else{
                $rules['lesson_file_from_library_edit'] = 'required|numeric';
            }
        }
        elseif($material_type->material_type_category == 'block'){
            if($material_type->material_type_slug == 'text'){
                $rules['lesson_text_edit'] = 'required|string|min:8';
            }
            elseif($material_type->material_type_slug == 'table'){
                $rules['lesson_table_edit'] = 'required|string|min:3';
                $rules['lesson_table_edit_options'] = 'required';
            }
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $lesson_material = LessonMaterial::where('lesson_id', '=', $request->lesson_id)
        ->where('lesson_material_id', '=', $request->lesson_material_id)
        ->first();

        if (!$lesson_material) {
            return response()->json(['error' => 'Lesson material is not found'], 404);
        }

        $lesson_material->annotation = $request->annotation;

        if($material_type->material_type_category == 'file' && $request->select_other_file == 'true'){
            if($request['upload_lesson_file_edit'] == 'true'){

                $file = $request->file('lesson_file_edit');

                if($file){
                    $file_name = $file->hashName();

                    $new_file = new MediaFile();
                    $new_file->file_name = $request['lesson_file_name_edit'];
                    $new_file->target = $file_name;

                    if($material_type->material_type_slug === 'video'){
                        $new_file->processing = 1;
                    }

                    $new_file->size = $file->getSize() / 1048576;
                    $new_file->material_type_id = $material_type->material_type_id;
                    $new_file->save();

                    $this->uploadFileService->uploadFile($file, $file_name, $material_type->material_type_slug);
                }
            }
            else{
                $findFile = MediaFile::findOrFail($request['lesson_file_from_library_edit']);
            }

            $lesson_material->file_id = $request['upload_lesson_file_edit'] == 'true' ? $new_file->file_id : $findFile->file_id;
        }
        elseif($material_type->material_type_category == 'block'){
            $new_block = new Block();

            if($material_type->material_type_slug == 'text'){
                $new_block->content = $request->lesson_text_edit;
            }
            elseif($material_type->material_type_slug == 'table'){
                $new_block->content = $request->lesson_table_edit;
                $new_block->options = $request->lesson_table_edit_options;
            }

            $new_block->material_type_id = $material_type->material_type_id;
            $new_block->save();

            $lesson_material->block_id = $new_block->block_id;
        }

        $lesson_material->save();

        return response()->json($lesson_material, 200);
    }

    public function order_materials(Request $request){
        $lesson_materials = json_decode($request->lesson_materials);

        foreach ($lesson_materials as $key => $lesson_material_item) {
            $lesson_material = LessonMaterial::where('lesson_material_id', $lesson_material_item->lesson_material_id)
            ->where('lesson_id', $request->lesson_id)
            ->first();

            $lesson_material->sort_num = $key + 1;
            $lesson_material->save();
        }

        return response()->json('order materials is success', 200);
    }

    public function delete_material(Request $request){
        $lesson_material = LessonMaterial::where('lesson_material_id', $request->lesson_material_id)
        ->where('lesson_id', $request->lesson_id)
        ->first();

        if(isset($lesson_material)){
            $lesson_material->delete();
            return response()->json('delete material is success', 200);
        }
    }

    public function get_courses_structure(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $courses = $this->courseService->getCourses($request);

        foreach ($courses as $c => $course) {
            $levels = $this->courseService->getCourseLevels($course->course_id, $language->lang_id);

            $course->levels = $levels;

            foreach ($levels as $l => $level) {
                $sections = $this->courseService->getLevelSections($level->level_id);

                $level->sections = $sections;

                foreach ($sections as $s => $section) {
                    $lessons = $this->courseService->getLessons($section->section_id, $language->lang_id);

                    $section->lessons = $lessons;
                }
            }
        }

        $attributes = new \stdClass();

        $attributes->courses = $courses;

        return response()->json($attributes, 200);
    }

    public function get_grade(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        // получаем пользователя по ID
        $user = User::findOrFail($request->user_id);

        $courses = $this->courseService->getCourses($request);

        foreach ($courses as $courseKey => $course) {
            $levels = $this->courseService->getCourseLevels($course->course_id, $language->lang_id);

            foreach ($levels as $levelKey => $level) {
                $levelCompletedPercent = 0;
                $sections = $this->courseService->getLevelSections($level->level_id);

                $level->available_status = $this->courseService->levelAvailableStatus($level, $user);
                
                if($level->available_status->is_available === true){
                    foreach ($sections as $sectionKey => $section) {
                        $sectionCompletedPercent = 0;

                        $lessons = $this->courseService->getLessons($section->section_id, $language->lang_id);

                        foreach ($lessons as $lessonKey => $lesson) {
                            $tasks_count = Task::leftJoin('task_options', 'tasks.task_id', '=', 'task_options.task_id')
                            ->where('tasks.lesson_id', '=', $lesson->lesson_id)
                            ->whereIn('task_options.show_on_platform', ['both', $this->schoolService->isAiSchoolDomain($user->school_id) ? 'b2c' : 'b2b'])
                            ->where('status_type_id', 1)
                            ->count();

                            $lesson->tasks_count = $tasks_count;

                            $lesson_progress = LessonProgress::where('lesson_id', $lesson->lesson_id)
                            ->where('learner_id', $request->user_id)
                            ->first();

                            if(isset($lesson_progress)){
                                $lesson->completed_tasks_percent = $lesson_progress->progress;
                                $sectionCompletedPercent += $lesson_progress->progress;
                            }
                            else{
                                $lesson->completed_tasks_percent = 0;
                            }
                        }

                        $section->lessons = $lessons;
                        $section->completed_percent = count($lessons) > 0
                        ? $sectionCompletedPercent / count($lessons)
                        : 0;

                        
                        // 👇 добавляем в общий процент уровня
                        $levelCompletedPercent += $section->completed_percent;
                    }
                }
                                
                // 👇 итоговый процент по уровню
                $level->completed_percent = count($sections) > 0
                ? $levelCompletedPercent / count($sections)
                : 0;

                $level->sections = $sections;
            }

            $levels = $levels
            ->sortByDesc('is_available_always')
            ->sortByDesc('completed_percent') // сначала сортируем по проценту
            ->sortByDesc('available_status.is_available')      // потом по доступности (она будет приоритетнее)
            ->values();

            $course->levels = $levels;
        }

        return response()->json(['courses' => $courses], 200);
    }

    public function get_level_grade(Request $request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $level = new \stdClass();

        // получаем пользователя по ID
        $user = User::findOrFail($request->user_id);

        $levelCompletedPercent = 0;
        
        $sections = $this->courseService->getLevelSections($request->level_id);
                
        foreach ($sections as $sectionKey => $section) {
            $sectionCompletedPercent = 0;

            $lessons = $this->courseService->getLessons($section->section_id, $language->lang_id);

            foreach ($lessons as $lessonKey => $lesson) {
                $tasks_count = Task::leftJoin('task_options', 'tasks.task_id', '=', 'task_options.task_id')
                ->where('tasks.lesson_id', '=', $lesson->lesson_id)
                ->whereIn('task_options.show_on_platform', ['both', $this->schoolService->isAiSchoolDomain($user->school_id) ? 'b2c' : 'b2b'])
                ->where('status_type_id', 1)
                ->count();

                $lesson->tasks_count = $tasks_count;

                $lesson_progress = LessonProgress::where('lesson_id', $lesson->lesson_id)
                ->where('learner_id', $request->user_id)
                ->first();

                if(isset($lesson_progress)){
                    $lesson->completed_tasks_percent = $lesson_progress->progress;
                    $sectionCompletedPercent += $lesson_progress->progress;
                }
                else{
                    $lesson->completed_tasks_percent = 0;
                }
            }

            $section->lessons = $lessons;
            $section->completed_percent = count($lessons) > 0
            ? $sectionCompletedPercent / count($lessons)
            : 0;

            
            // 👇 добавляем в общий процент уровня
            $levelCompletedPercent += $section->completed_percent;
        }

        $level->sections = $sections;
                                
        // 👇 итоговый процент по уровню
        $level->completed_percent = count($sections) > 0
        ? $levelCompletedPercent / count($sections)
        : 0;

        return response()->json(['level' => $level], 200);
    }

    public function get_lesson_grade(Request $request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $lesson = Lesson::findOrFail($request->lesson_id);

        $lesson->tasks = $this->taskService->getLessonTasks($lesson->lesson_id, $language, false);

        $completedTasksCount = 0;
        $completedTasksPercent = 0;

        $results = $this->taskService->getTaskResults($lesson->tasks->map(function ($task) use ($request) {
            return [$task->task_id, $request->user_id];
        })->all());

        foreach ($lesson->tasks as $key => $task) {
            $task->task_result = $results[$this->taskService->taskResultKey($task->task_id, $request->user_id)];

            if ($task->task_result && $task->task_result->completed === true) {
                $completedTasksCount++;
                $completedTasksPercent += $task->task_result->percentage;
            }
        }

        $lesson->completed_tasks_count = $completedTasksCount;
        $lesson->completed_tasks_percent = count($lesson->tasks) > 0
            ? $completedTasksPercent / count($lesson->tasks)
            : 0;

        return response()->json($lesson, 200);    
    }

    public function send_request(Request $request)
    {
        $rules = [
            'location_id' => 'required|numeric',
            'school_id' => 'required|numeric',
            'lang' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);

        app()->setLocale($request->lang);

        $language = Language::where('lang_tag', '=', $request->lang)->first();

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $school = School::findOrFail($request->school_id);

        return response()->json($school->school_domain, 200);

        // $level = CourseLevel::leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
        // ->leftJoin('courses', 'course_levels.course_id', '=', 'courses.course_id')
        // ->leftJoin('courses_lang', 'courses.course_id', '=', 'courses_lang.course_id')
        // ->select(
        //     'course_levels_lang.level_name',
        //     'courses_lang.course_name'
        // )
        // ->where('course_levels.level_id', '=', $request->level_id)
        // ->where('course_levels_lang.lang_id', '=', $language->lang_id)
        // ->where('courses_lang.lang_id', '=', $language->lang_id)
        // ->first();

        // if(isset($level)){
        //     $mail_body = new \stdClass();
        //     $mail_body->subject = 'Запрос на курс: '.$level->course_name.' ('.$level->level_name.')';
        //     $mail_body->course_name = $level->course_name;
        //     $mail_body->level_name = $level->level_name;
        //     $mail_body->name = $request->first_name;
        //     $mail_body->phone = $request->phone;
        //     $mail_body->lang = $language->lang_name;

        //     $school = School::findOrFail($request->school_id);

        //     try {
        //         Mail::to($school->email)->send(new CourseRequestMail($mail_body));
        //         Log::info("Письмо успешно отправлено на {$school->email}");
        //     } catch (\Exception $e) {
        //         Log::error("Ошибка при отправке письма: " . $e->getMessage());
        //         return response()->json(['error' => $e->getMessage()], 500);
        //     }

        //     return response()->json('success', 200);
        // }
        // else{
        //     return response()->json(['error' => 'Level not found'], 404);
        // }
    }

    public function find_promo_code(Request $request){
        $rules = [
            'code' => 'required|string',
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $promo_code = PromoCode::where('promo_name', '=', $request->code)
        ->where('status_type_id', 1)
        ->first();

        if(isset($promo_code) && $promo_code->discount_percent > 0){

            if($promo_code->limit === 0){
                return response()->json(['promo_code' => ['limit_has_expired']], 422);
            }

            if(isset($promo_code->expiration_at)){
                if (now()->greaterThan(Carbon::parse($promo_code->expiration_at))){
                    return response()->json(['promo_code' => ['date_expired']], 422);
                }
            }

            return response()->json($promo_code, 200);
        }
        else{
            return response()->json(['promo_code' => ['not_found']], 422);
        }
    }
}