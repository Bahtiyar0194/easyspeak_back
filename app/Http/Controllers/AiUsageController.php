<?php

namespace App\Http\Controllers;

use App\Services\AiUsage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Расходы на ИИ за месяц — только суперадмин: по школам и по функциям.
 * Записи — App\Services\AiUsage (таблица ai_usage)
 */
class AiUsageController extends Controller
{
    public function summary(Request $request)
    {
        if (!auth()->user()->hasRole('super_admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->month) ? $request->month : now()->format('Y-m');
        $from = Carbon::createFromFormat('Y-m-d', $month . '-01')->startOfDay();
        $to = $from->copy()->addMonth();

        $usage = DB::table('ai_usage')->where('created_at', '>=', $from)->where('created_at', '<', $to);

        $byFeature = (clone $usage)
            ->groupBy('feature')
            ->get(['feature', DB::raw('count(*) as requests'), DB::raw('sum(cost_usd) as cost')])
            ->map(fn ($r) => ['feature' => $r->feature, 'requests' => (int) $r->requests, 'cost' => round((float) $r->cost, 4)])
            ->sortByDesc('cost')
            ->values();

        $costBySchool = (clone $usage)
            ->groupBy('school_id')
            ->get(['school_id', DB::raw('count(*) as requests'), DB::raw('sum(cost_usd) as cost')])
            ->keyBy(fn ($r) => (int) $r->school_id);

        // Уроки с ИИ — по школе курса; курсы платформы — school_id 0
        $lessonsBySchool = DB::table('ai_lesson_generations')
            ->join('course_sections', 'course_sections.section_id', '=', 'ai_lesson_generations.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->join('courses', 'courses.course_id', '=', 'course_levels.course_id')
            ->where('ai_lesson_generations.status', '!=', 'failed')
            ->where('ai_lesson_generations.created_at', '>=', $from)
            ->where('ai_lesson_generations.created_at', '<', $to)
            ->groupBy('courses.school_id')
            ->pluck(DB::raw('count(*) as cnt'), DB::raw('coalesce(courses.school_id, 0) as sid'));

        $schoolIds = collect($costBySchool->keys())->merge($lessonsBySchool->keys())->map(fn ($id) => (int) $id)->unique();

        $schools = DB::table('schools')
            ->leftJoin('types_of_subscription_plans', 'types_of_subscription_plans.subscription_plan_id', '=', 'schools.subscription_plan_id')
            ->whereIn('schools.school_id', $schoolIds->filter()->all())
            ->get(['schools.school_id', 'schools.school_name', 'schools.school_domain', 'types_of_subscription_plans.ai_lessons_per_month'])
            ->keyBy('school_id');

        $bySchool = $schoolIds->map(function ($id) use ($schools, $costBySchool, $lessonsBySchool) {
            $school = $schools[$id] ?? null;
            $cost = $costBySchool[$id] ?? null;

            return [
                'school_id' => $id ?: null,
                'school_name' => $school ? html_entity_decode($school->school_name) : null,
                'school_domain' => $school->school_domain ?? null,
                'lessons' => (int) ($lessonsBySchool[$id] ?? 0),
                'lessons_limit' => $school ? (int) $school->ai_lessons_per_month : null,
                'requests' => $cost ? (int) $cost->requests : 0,
                'cost' => $cost ? round((float) $cost->cost, 4) : 0,
            ];
        })->sortByDesc('cost')->values();

        return response()->json([
            'month' => $month,
            'months' => collect(range(0, 11))->map(fn ($i) => now()->startOfMonth()->subMonths($i)->format('Y-m')),
            'total' => [
                'cost' => round((float) (clone $usage)->sum('cost_usd'), 4),
                'requests' => (clone $usage)->count(),
                'lessons' => (int) $lessonsBySchool->sum(),
            ],
            'by_school' => $bySchool,
            'by_feature' => $byFeature,
            'features' => AiUsage::FEATURES,
        ], 200);
    }
}
