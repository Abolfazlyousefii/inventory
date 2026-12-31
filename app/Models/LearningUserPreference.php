<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningUserPreference extends Model
{
    // Mini-player and Picture-in-Picture are configured per user and per lesson
    // in LearningLessonPreference. This model now stores account-wide defaults.
    protected $fillable = ['user_id', 'playback_rate'];

    protected function casts(): array
    {
        return [
            'playback_rate' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
