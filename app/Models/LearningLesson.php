<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LearningLesson extends Model
{
    protected $fillable = [
        'learning_course_id', 'title', 'slug', 'summary', 'description', 'duration_seconds',
        'is_published', 'sort_order', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'duration_seconds' => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(LearningCourse::class, 'learning_course_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(LearningMedia::class, 'learning_lesson_id')->orderBy('id');
    }

    public function videoMedia(): HasOne
    {
        return $this->hasOne(LearningMedia::class, 'learning_lesson_id')
            ->where('kind', 'video')->where('status', 'ready')->where('is_primary', true);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(LearningMedia::class, 'learning_lesson_id')
            ->where('kind', 'attachment')->where('status', 'ready')->orderBy('id');
    }

    public function progress(): HasMany
    {
        return $this->hasMany(LearningProgress::class, 'learning_lesson_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(LearningNote::class, 'learning_lesson_id');
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(LearningRating::class, 'learning_lesson_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeReadyForPublication(Builder $query): Builder
    {
        return $query->where('is_published', true)->whereHas('videoMedia');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->readyForPublication()
            ->whereHas('course', fn (Builder $course) => $course->where('is_published', true)
                ->whereHas('category', fn (Builder $category) => $category
                    ->active()
                    ->eligibleForLearning()));
    }
}
