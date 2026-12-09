<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Генерация урока ИИ (App\Services\AiLessonService): бриф, план, ход создания
class AiLessonGeneration extends Model
{
    protected $table = 'ai_lesson_generations';
    protected $primaryKey = 'generation_id';

    protected $casts = [
        'brief' => 'array',
        'plan' => 'array',
    ];
}
