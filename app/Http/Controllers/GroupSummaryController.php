<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use App\Services\GroupStatus;
use App\Services\SchoolService;

/**
 * Сводка успеваемости группы: строка на ученика.
 *
 * Считаются только уроки группы, которые уже начались (и, если задан период,
 * попали в него), и только с момента, когда ученик вступил в группу — новичка
 * не наказываем за уроки до его прихода.
 *
 *  - посещаемость — заходил ли ученик в конференцию урока (conference_members);
 *  - пропуски подряд — сколько последних уроков пропущено подряд;
 *  - задания — сданные из заданий этих уроков, на проверке — ждут учителя;
 *  - средний результат — средний процент по сданным заданиям;
 *  - прогресс по программе — как в окне «Успеваемость» ученика: среднее по
 *    урокам раздела, затем по разделам уровня (за всё время, без периода);
 *  - последняя активность — вход на урок группы или сдача любого задания;
 *  - оплачено вперёд — оплаченные будущие уроки группы (только администрации).
 *
 * Журнал (тот же ответ): lessons — проведённые уроки от старых к новым,
 * у ученика cells[conference_id] — был ли на уроке и задания этого урока.
 * Урок до вступления в группу — клетки нет (на фронтенде «—»)
 */
class GroupSummaryController extends Controller
{
    protected $schoolService;

    public function __construct(SchoolService $schoolService)
    {
        $this->schoolService = $schoolService;
    }

    public function get(Request $request, $group_id)
    {
        $user = auth()->user();

        $group = DB::table('groups')
            ->join('users as mentor', 'mentor.user_id', '=', 'groups.mentor_id')
            ->where('groups.group_id', $group_id)
            ->where('groups.status_type_id', '!=', GroupStatus::removedId())
            ->select('groups.group_id', 'groups.level_id', 'groups.start_lesson_id', 'groups.mentor_id', 'mentor.school_id')
            ->first();

        if (!$group || (!$user->hasRole('super_admin') && (int) $group->school_id !== (int) $user->school_id)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        // Администрация школы — любую группу, учитель — только свою
        $isAdmin = $user->hasRole(['super_admin', 'school_owner', 'school_admin']);
        if (!$isAdmin && (int) $group->mentor_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $from = $request->filled('from') ? Carbon::parse($request->input('from'))->startOfDay() : null;
        $to = $request->filled('to') ? Carbon::parse($request->input('to'))->endOfDay() : null;
        $now = now();

        $members = DB::table('group_members')
            ->join('users', 'users.user_id', '=', 'group_members.member_id')
            ->where('group_members.group_id', $group_id)
            ->whereIn('group_members.status_type_id', GroupStatus::memberStatuses())
            ->select('users.user_id', 'users.last_name', 'users.first_name', 'users.avatar', 'group_members.created_at as joined_at')
            ->orderBy('users.last_name')
            ->orderBy('users.first_name')
            ->get();

        $learnerIds = $members->pluck('user_id')->all();

        // Начавшиеся уроки группы за период, от новых к старым
        $held = DB::table('conferences')
            ->where('group_id', $group_id)
            ->where('start_time', '<=', $now)
            ->when($from, fn ($q) => $q->where('start_time', '>=', $from))
            ->when($to, fn ($q) => $q->where('start_time', '<=', $to))
            ->orderByDesc('start_time')
            ->get(['conference_id', 'lesson_id', 'start_time']);

        $lessonNames = DB::table('lessons')
            ->whereIn('lesson_id', $held->pluck('lesson_id')->unique())
            ->pluck('lesson_name', 'lesson_id');

        $attendance = DB::table('conference_members')
            ->whereIn('conference_id', $held->pluck('conference_id'))
            ->whereIn('member_id', $learnerIds)
            ->get(['conference_id', 'member_id', 'created_at']);
        $attended = [];
        foreach ($attendance as $row) {
            $attended[$row->member_id][$row->conference_id] = $row->created_at;
        }

        // Задания уроков, которые уже прошли: только видимые в школе
        $platform = $this->schoolService->isAiSchoolDomain($group->school_id) ? 'b2c' : 'b2b';
        $tasksByLesson = DB::table('tasks')
            ->join('task_options', 'task_options.task_id', '=', 'tasks.task_id')
            ->whereIn('tasks.lesson_id', $held->pluck('lesson_id')->unique())
            ->where('tasks.status_type_id', 1)
            ->whereIn('task_options.show_on_platform', ['both', $platform])
            ->get(['tasks.task_id', 'tasks.lesson_id'])
            ->groupBy('lesson_id')
            ->map(fn ($rows) => $rows->pluck('task_id')->unique()->values()->all());

        $allTaskIds = $tasksByLesson->flatten()->unique()->values()->all();
        $completed = DB::table('completed_tasks')
            ->whereIn('learner_id', $learnerIds)
            ->whereIn('task_id', $allTaskIds)
            ->get(['learner_id', 'task_id', 'is_completed', 'progress'])
            ->groupBy('learner_id')
            ->map(fn ($rows) => $rows->keyBy('task_id'));

        // Последняя сданная работа — по любому заданию
        $lastTask = DB::table('completed_tasks')
            ->whereIn('learner_id', $learnerIds)
            ->groupBy('learner_id')
            ->selectRaw('learner_id, MAX(updated_at) as last_at')
            ->pluck('last_at', 'learner_id');

        $lastVisit = DB::table('conference_members')
            ->join('conferences', 'conferences.conference_id', '=', 'conference_members.conference_id')
            ->where('conferences.group_id', $group_id)
            ->whereIn('conference_members.member_id', $learnerIds)
            ->groupBy('conference_members.member_id')
            ->selectRaw('conference_members.member_id, MAX(conference_members.created_at) as last_at')
            ->pluck('last_at', 'member_id');

        $programPercent = $this->programPercent($group->level_id, $learnerIds, $group->start_lesson_id);

        // Оплаченные будущие уроки группы — только администрации
        $paidAhead = [];
        if ($isAdmin) {
            $futureLessons = DB::table('conferences')
                ->where('group_id', $group_id)
                ->where('start_time', '>', $now)
                ->pluck('lesson_id')
                ->unique();
            $paidAhead = DB::table('bought_lessons')
                ->whereIn('learner_id', $learnerIds)
                ->whereIn('lesson_id', $futureLessons)
                ->groupBy('learner_id')
                ->selectRaw('learner_id, COUNT(DISTINCT lesson_id) as paid')
                ->pluck('paid', 'learner_id')
                ->all();
        }

        $learners = $members->map(function ($member) use ($held, $attended, $tasksByLesson, $completed, $lastTask, $lastVisit, $programPercent, $paidAhead, $isAdmin) {
            // Уроки с момента вступления в группу
            $joined = Carbon::parse($member->joined_at)->startOfDay();
            $mine = $held->filter(fn ($c) => Carbon::parse($c->start_time)->gte($joined))->values();

            $visits = $attended[$member->user_id] ?? [];
            $attendedCount = $mine->filter(fn ($c) => isset($visits[$c->conference_id]))->count();

            $missedInRow = 0;
            foreach ($mine as $conference) {
                if (isset($visits[$conference->conference_id])) {
                    break;
                }
                $missedInRow++;
            }

            $taskIds = $mine->pluck('lesson_id')->unique()
                ->flatMap(fn ($lessonId) => $tasksByLesson[$lessonId] ?? [])
                ->unique();
            $done = ($completed[$member->user_id] ?? collect())->only($taskIds->all());

            // Клетки журнала: урок за уроком
            $mineCompleted = $completed[$member->user_id] ?? collect();
            $cells = [];
            foreach ($mine as $conference) {
                $lessonTasks = $tasksByLesson[$conference->lesson_id] ?? [];
                $lessonDone = $mineCompleted->only($lessonTasks);
                $cells[$conference->conference_id] = [
                    'attended' => isset($visits[$conference->conference_id]),
                    'tasks_total' => count($lessonTasks),
                    'tasks_done' => $lessonDone->count(),
                    'tasks_pending' => $lessonDone->where('is_completed', 0)->count(),
                    'avg_result' => $lessonDone->count() ? round($lessonDone->avg('progress')) : null,
                ];
            }

            $last = collect([$lastTask[$member->user_id] ?? null, $lastVisit[$member->user_id] ?? null])
                ->filter()
                ->max();

            return [
                'user_id' => $member->user_id,
                'last_name' => $member->last_name,
                'first_name' => $member->first_name,
                'avatar' => $member->avatar,
                'held' => $mine->count(),
                'attended' => $attendedCount,
                'attendance_percent' => $mine->count() ? round($attendedCount / $mine->count() * 100) : null,
                'missed_in_row' => $missedInRow,
                'tasks_total' => $taskIds->count(),
                'tasks_done' => $done->count(),
                'tasks_pending' => $done->where('is_completed', 0)->count(),
                'avg_result' => $done->count() ? round($done->avg('progress')) : null,
                'program_percent' => round($programPercent[$member->user_id] ?? 0),
                'last_activity' => $last,
                'paid_ahead' => $isAdmin ? (int) ($paidAhead[$member->user_id] ?? 0) : null,
                'cells' => (object) $cells,
            ];
        })->values();

        return response()->json([
            'held' => $held->count(),
            'show_payments' => $isAdmin,
            'lessons' => $held->reverse()->values()->map(fn ($c) => [
                'conference_id' => $c->conference_id,
                'lesson_id' => $c->lesson_id,
                'lesson_name' => $lessonNames[$c->lesson_id] ?? '',
                'start_time' => $c->start_time,
            ]),
            'learners' => $learners,
        ], 200);
    }

    /**
     * Прогресс по программе уровня — та же формула, что в get_level_grade:
     * среднее по урокам раздела, затем среднее по разделам.
     * Группа начала со стартового урока — считаем от него: уроки до него
     * и разделы, где не осталось уроков, не учитываются
     */
    protected function programPercent($levelId, array $learnerIds, $startLessonId = null): array
    {
        $programIds = app(\App\Services\CourseService::class)->levelLessonIdsFrom($levelId, $startLessonId);

        $lessons = DB::table('lessons')
            ->join('course_sections', 'course_sections.section_id', '=', 'lessons.section_id')
            ->where('course_sections.level_id', $levelId)
            ->whereIn('lessons.lesson_id', $programIds)
            ->get(['lessons.lesson_id', 'lessons.section_id']);

        // Без стартового урока — как раньше: все разделы уровня
        $sectionsCount = $startLessonId
            ? $lessons->pluck('section_id')->unique()->count()
            : DB::table('course_sections')->where('level_id', $levelId)->count();
        if (!$sectionsCount || !$learnerIds) {
            return [];
        }

        $lessonsInSection = $lessons->groupBy('section_id')->map->count();
        $sectionOf = $lessons->pluck('section_id', 'lesson_id');

        $progress = DB::table('lesson_progress')
            ->whereIn('learner_id', $learnerIds)
            ->whereIn('lesson_id', $lessons->pluck('lesson_id'))
            ->get(['learner_id', 'lesson_id', 'progress']);

        $sum = [];
        foreach ($progress as $row) {
            $sectionId = $sectionOf[$row->lesson_id];
            $sum[$row->learner_id][$sectionId] = ($sum[$row->learner_id][$sectionId] ?? 0) + $row->progress;
        }

        $result = [];
        foreach ($sum as $learnerId => $sections) {
            $total = 0;
            foreach ($sections as $sectionId => $value) {
                $total += $value / $lessonsInSection[$sectionId];
            }
            $result[$learnerId] = $total / $sectionsCount;
        }

        return $result;
    }
}
