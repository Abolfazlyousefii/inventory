<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LearningCategory extends Model
{
    protected $fillable = [
        'name', 'slug', 'sidebar_key', 'is_custom', 'description', 'is_active', 'sort_order', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_custom' => 'boolean',
        ];
    }

    public function courses(): HasMany
    {
        return $this->hasMany(LearningCourse::class, 'learning_category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForSidebarSections(Builder $query): Builder
    {
        return $query->whereIn('sidebar_key', array_keys(self::sidebarSectionLabels()));
    }

    public function scopeCustom(Builder $query): Builder
    {
        return $query->where('is_custom', true)->whereNull('sidebar_key');
    }

    /**
     * Categories that may contain employee-facing learning content:
     * fixed ERP sidebar sections or admin-created education-only categories.
     */
    public function scopeEligibleForLearning(Builder $query): Builder
    {
        return $query->where(function (Builder $categories): void {
            $categories->whereIn('sidebar_key', array_keys(self::sidebarSectionLabels()))
                ->orWhere(fn (Builder $custom) => $custom->where('is_custom', true)->whereNull('sidebar_key'));
        });
    }

    public function isEligibleForLearning(): bool
    {
        return ($this->is_custom && blank($this->sidebar_key)) || array_key_exists((string) $this->sidebar_key, self::sidebarSectionLabels());
    }

    public function isAvailableForLearning(): bool
    {
        return $this->is_active && $this->isEligibleForLearning();
    }

    public static function sidebarSectionLabels(): array
    {
        return (array) config('learning.sidebar_sections', [
            'products' => 'کالاهای آریا',
            'warehouse' => config('app.warehouse_section_name', 'انبارداری شرکت آریا'),
            'sales' => 'بازرگانی و فروش',
            'finance' => 'مالی',
            'personnel' => 'پرسنل و همکاری',
            'config' => 'پیکربندی',
        ]);
    }

    public function getNameAttribute(mixed $value): string
    {
        if ($this->sidebar_key && isset(self::sidebarSectionLabels()[$this->sidebar_key])) {
            return self::sidebarSectionLabels()[$this->sidebar_key];
        }

        return (string) $value;
    }
}
