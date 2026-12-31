<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningProgress extends Model
{
    protected $fillable = [
        'user_id', 'learning_lesson_id', 'last_position_seconds', 'max_position_seconds',
        'duration_seconds', 'completed_at', 'last_watched_at',
    ];

    protected function casts(): array
    {
        return [
            'last_position_seconds' => 'integer',
            'max_position_seconds' => 'integer',
            'duration_seconds' => 'integer',
            'completed_at' => 'datetime',
            'last_watched_at' => 'datetime',
        ];
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(LearningLesson::class, 'learning_lesson_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getProgressPercentAttribute(): int
    {
        if (! $this->duration_seconds) {
            return $this->completed_at ? 100 : 0;
        }

        return min(100, (int) round(($this->max_position_seconds / $this->duration_seconds) * 100));
    }
}
