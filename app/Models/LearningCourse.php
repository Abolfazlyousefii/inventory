<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LearningCourse extends Model
{
    protected $fillable = [
        'learning_category_id', 'title', 'slug', 'description', 'is_published', 'sort_order', 'created_by',
    ];

    protected function casts(): array
    {
        return ['is_published' => 'boolean'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(LearningCategory::class, 'learning_category_id');
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(LearningLesson::class, 'learning_course_id')->orderBy('sort_order')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true)
            ->whereHas('category', fn (Builder $category) => $category
                ->active()
                ->eligibleForLearning())
            ->whereHas('lessons', fn (Builder $lesson) => $lesson->readyForPublication());
    }

    public function scopeWithPublishedLessonCount(Builder $query): Builder
    {
        return $query->withCount(['lessons as published_lessons_count' => fn (Builder $lesson) => $lesson->readyForPublication()]);
    }
}
