<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\CourseAccess;

/**
 * Доступ к контенту курса: ->middleware('course_access:view') или 'course_access:edit'.
 *
 * Курс определяется по параметрам маршрута (task_id, lesson_id, section_id,
 * lesson_material_id, word_id, sentence_id, course_slug) и по course_id из
 * запроса (словарь / предложения). Если параметров несколько — доступ нужен
 * ко всем найденным курсам (например, перенос слова в другой курс).
 *
 * Пара «урок + задание / материал» должна совпадать: иначе можно было бы
 * передать свой урок, а изменить чужое задание.
 */
class CourseAccessMiddleware
{
    protected $access;

    public function __construct(CourseAccess $access)
    {
        $this->access = $access;
    }

    public function handle(Request $request, Closure $next, string $mode = 'view')
    {
        $params = $request->route() ? $request->route()->parameters() : [];
        if ($request->filled('course_id')) {
            $params['course_id'] = $request->input('course_id');
        }

        // Задание / материал должны принадлежать указанному уроку
        if (!empty($params['lesson_id']) && !empty($params['task_id'])) {
            $taskLesson = DB::table('tasks')->where('task_id', $params['task_id'])->value('lesson_id');
            if ((int) $taskLesson !== (int) $params['lesson_id']) {
                return response()->json(['message' => 'Not found'], 404);
            }
        }
        if (!empty($params['lesson_id']) && !empty($params['lesson_material_id'])) {
            $materialLesson = DB::table('lesson_materials')
                ->where('lesson_material_id', $params['lesson_material_id'])
                ->value('lesson_id');
            if ((int) $materialLesson !== (int) $params['lesson_id']) {
                return response()->json(['message' => 'Not found'], 404);
            }
        }

        $courseIds = $this->access->resolveCourseIds($params);

        // У маршрута нет параметров курса — курс берётся из формы (добавление
        // слова, фразы). Не выбран — это ошибка заполнения: 422 с текстом под
        // полем, а не страница ошибки. Поле «Выберите курс» отключено и в запрос
        // не попадает, поэтому смотрим на пустоту, а не на наличие поля
        $routeParams = $request->route() ? $request->route()->parameters() : [];
        if (empty($courseIds) && empty($routeParams) && !$request->filled('course_id')) {
            return response()->json(
                \Validator::make($request->only('course_id'), ['course_id' => 'required'])->errors(),
                422
            );
        }

        // Маршрут без параметров курса под этой проверкой — ошибка настройки:
        // закрыто, пока не исправят, а не открыто
        if (empty($courseIds)) {
            return response()->json(['message' => 'Course is not specified'], 403);
        }

        if (in_array(null, $courseIds, true)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        // Только слово / фраза (образовательная программа): курс EasySpeak, скрытый
        // школой, остаётся источником ресурсов для её заданий
        $contentKeys = ['task_id', 'lesson_material_id', 'lesson_id', 'section_id', 'level_id', 'course_slug', 'course_id'];
        $forResources = (!empty($params['word_id']) || !empty($params['sentence_id']))
            && !array_filter($contentKeys, fn ($key) => !empty($params[$key]));

        $user = $request->user();
        foreach (array_unique(array_values($courseIds)) as $courseId) {
            $course = $this->access->findCourse($courseId);
            $allowed = $mode === 'edit'
                ? $this->access->canEdit($user, $course)
                : $this->access->canView($user, $course, $forResources);

            if (!$allowed) {
                return response()->json(['message' => 'Forbidden'], 403);
            }

            // В контент курса — только файлы, слова и фразы платформы или школы этого курса
            if ($mode === 'edit' && !$this->access->requestRefsAllowed($request, $course)) {
                return response()->json(['message' => 'Forbidden resource'], 403);
            }
        }

        return $next($request);
    }
}
