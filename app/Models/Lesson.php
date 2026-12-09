<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Lesson extends Model
{
    use HasFactory;
    protected $table = 'lessons';
    protected $primaryKey = 'lesson_id';

    // Черновик (урок от ИИ до проверки методистом) — true/false, а не 0/1
    protected $casts = ['is_draft' => 'boolean'];

    const SHOW = 1;
    const HIDE = 2;

    /**
     * Уроки, которые видят ученики и которые идут в расписание и прогресс:
     * не черновик и не скрыт
     */
    public function scopeForLearners($query)
    {
        return $query->where('lessons.is_draft', false)
            ->where('lessons.show_status_id', self::SHOW);
    }

    /** Урок видят ученики (не черновик и не скрыт) */
    public function visibleForLearners(): bool
    {
        return !$this->is_draft && (int) $this->show_status_id === self::SHOW;
    }

    public function tasks()
    {
        return $this->hasMany(Task::class, 'lesson_id');
    }
}