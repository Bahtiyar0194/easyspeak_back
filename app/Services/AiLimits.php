<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Лимит уроков с ИИ: уроков в месяц по тарифу школы, владеющей курсом.
 * Курсы платформы (school_id = null) — без лимита. Неудачные генерации
 * в лимит не входят. Месяц календарный, лимит обновляется 1-го числа
 */
class AiLimits
{
    /** Школа курса раздела; null — курс платформы */
    public function schoolForSection($sectionId): ?int
    {
        $schoolId = DB::table('course_sections')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->join('courses', 'courses.course_id', '=', 'course_levels.course_id')
            ->where('course_sections.section_id', $sectionId)
            ->value('courses.school_id');

        return $schoolId ? (int) $schoolId : null;
    }

    /**
     * Лимит школы: ['unlimited' => bool, 'used' => int, 'total' => int,
     * 'left' => int, 'resets_at' => 'Y-m-d']
     */
    public function lessons(?int $schoolId): array
    {
        $resetsAt = now()->startOfMonth()->addMonth()->toDateString();

        if (!$schoolId) {
            return ['unlimited' => true, 'used' => 0, 'total' => 0, 'left' => 0, 'resets_at' => $resetsAt];
        }

        $total = (int) DB::table('schools')
            ->join('types_of_subscription_plans', 'types_of_subscription_plans.subscription_plan_id', '=', 'schools.subscription_plan_id')
            ->where('schools.school_id', $schoolId)
            ->value('types_of_subscription_plans.ai_lessons_per_month');

        $used = $this->usedLessons($schoolId);

        return [
            'unlimited' => false,
            'used' => $used,
            'total' => $total,
            'left' => max(0, $total - $used),
            'resets_at' => $resetsAt,
        ];
    }

    public function forSection($sectionId): array
    {
        return $this->lessons($this->schoolForSection($sectionId));
    }

    /** Уроков с ИИ в курсах школы за текущий месяц (кроме неудачных) */
    public function usedLessons(int $schoolId): int
    {
        return DB::table('ai_lesson_generations')
            ->join('course_sections', 'course_sections.section_id', '=', 'ai_lesson_generations.section_id')
            ->join('course_levels', 'course_levels.level_id', '=', 'course_sections.level_id')
            ->join('courses', 'courses.course_id', '=', 'course_levels.course_id')
            ->where('courses.school_id', $schoolId)
            ->where('ai_lesson_generations.status', '!=', 'failed')
            ->where('ai_lesson_generations.created_at', '>=', now()->startOfMonth())
            ->count();
    }

    /** Исчерпан ли суточный потолок запросов мастера (план, «Другой вариант», темы) */
    public function dailyRequestsExceeded($sectionId): bool
    {
        $schoolId = $this->schoolForSection($sectionId);
        if (!$schoolId) {
            return false;
        }

        $count = DB::table('ai_usage')
            ->where('school_id', $schoolId)
            ->whereIn('feature', AiUsage::LESSON_REQUESTS)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        return $count >= (int) config('ai_usage.daily_lesson_requests', 100);
    }

    /** Для карточки «Моя школа»: лимит уроков и число запросов ИИ по функциям за месяц (без денег) */
    public function schoolSummary(int $schoolId): array
    {
        $features = DB::table('ai_usage')
            ->where('school_id', $schoolId)
            ->where('created_at', '>=', now()->startOfMonth())
            ->groupBy('feature')
            ->pluck(DB::raw('count(*) as cnt'), 'feature');

        return [
            'lessons' => $this->lessons($schoolId),
            'requests' => $features->sum(),
            'features' => $features,
        ];
    }
}
