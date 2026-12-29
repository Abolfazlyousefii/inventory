<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Legacy bridge/profile for asset documents.
 * Manual management routes are disabled; records are preserved for asset_documents.personnel_id compatibility.
 */
class AssetPersonnel extends Model
{
    protected $table = 'asset_personnel';

    protected $fillable = [
        'user_id',
        'user_name_snapshot',
        'full_name',
        'personnel_code',
        'national_code',
        'department',
        'position',
        'mobile',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function documents()
    {
        return $this->hasMany(AssetDocument::class, 'personnel_id');
    }

    public function scopeWithoutArchived($query)
    {
        return $query->where(fn ($q) => $q->whereNull('user_id')
            ->orWhereNotIn('user_id', \App\Support\ArchivedUsers::ids()));
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->withoutArchived();
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
