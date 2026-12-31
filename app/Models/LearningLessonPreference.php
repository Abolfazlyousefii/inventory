<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningLessonPreference extends Model
{
    protected $fillable = [
        'user_id',
        'learning_lesson_id',
        'mini_player_enabled',
        'pip_enabled',
        'playback_rate',
    ];

    protected function casts(): array
    {
        return [
            'mini_player_enabled' => 'boolean',
            'pip_enabled' => 'boolean',
            'playback_rate' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(LearningLesson::class, 'learning_lesson_id');
    }
}
