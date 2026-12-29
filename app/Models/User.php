<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Support\ArchivedUsers;
use App\Support\PermissionCatalog;
use App\Support\SalesQueueAccess;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;
    use HasRoles;
    protected $attributes = ['show_in_organization_chart' => true];
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'external_crm_id',
        'crm_user_id',
        'name',
        'email',
        'phone',
        'username',
        'is_active',
        'can_access_erp',
        'is_seller',
        'sync_source',
        'is_crm_managed',
        'crm_role_raw',
        'synced_at',
        'last_crm_payload',
        'crm_created_at',
        'crm_updated_at',
        'avatar',
        'department',
        'position',
        'personnel_code',
        'branch',
        'password',
        'manager_id',
        'manager_crm_user_id',
        'organization_managed_locally',
        'organization_level',
        'show_in_organization_chart',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'profile_national_code',
        'profile_birth_date',
        'profile_city',
        'profile_contact_phone',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_access_erp' => 'boolean',
            'is_seller' => 'boolean',
            'is_crm_managed' => 'boolean',
            'organization_managed_locally' => 'boolean',
            'show_in_organization_chart' => 'boolean',
            'profile_national_code' => 'encrypted',
            'profile_birth_date' => 'date',
            'synced_at' => 'datetime',
            'crm_created_at' => 'datetime',
            'crm_updated_at' => 'datetime',
            'crm_role_raw' => 'array',
            'last_crm_payload' => 'array',
        ];
    }

    public function messengerProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MessengerProfile::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function directReports(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function commissionTargets()
    {
        return $this->hasMany(CommissionTarget::class, 'seller_id');
    }

    public function scopeActiveSellers($query)
    {
        return $query->activeErpUsers()->where('is_seller', true);
    }

    public function canUseSellerBusinessCard(): bool
    {
        return $this->is_active && $this->can_access_erp && $this->is_seller;
    }

    public function profileContactPhone(): ?string
    {
        return $this->profile_contact_phone ?? $this->phone;
    }

    public function sellerBusinessCard(): HasOne
    {
        return $this->hasOne(SellerBusinessCard::class);
    }

    public function scopeActiveErpUsers($query)
    {
        return $query->withoutArchived()->where('is_active', true)->where('can_access_erp', true);
    }

    public function scopeWithoutArchived($query)
    {
        $ids = ArchivedUsers::ids();

        return $ids ? $query->whereNotIn($this->qualifyColumn('id'), $ids) : $query;
    }

    /** For presentation outside GET requests, e.g. POST print previews. */
    public function displayStaffName(): ?string
    {
        return ArchivedUsers::display($this->getKey(), $this->name);
    }

    // Keep historical relations intact, even for projections loading only id and name.
    // Write workflows and imports must still read the original account attributes.
    public function getAttributeValue($key)
    {
        if (in_array($key, ['name', 'username', 'phone', 'email', 'avatar', 'personnel_code', 'profile_contact_phone', 'profile_national_code'], true)
            && ArchivedUsers::contains($this->attributes['id'] ?? null)
            && ArchivedUsers::isWebRead()) {
            return $key === 'name' ? ArchivedUsers::LABEL : null;
        }

        return parent::getAttributeValue($key);
    }

    public function attributesToArray(): array
    {
        if (ArchivedUsers::contains($this->attributes['id'] ?? null) && ArchivedUsers::isWebRead()) {
            return ['id' => $this->getKey(), 'name' => ArchivedUsers::LABEL];
        }

        return parent::attributesToArray();
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(AccessPermission::class, 'user_permissions', 'user_id', 'permission_id')
            ->withTimestamps();
    }

    public function hasPermission(string $key): bool
    {
        if ($key === 'page.settings.cny_pricing') {
            // Deliberately do not inherit this sensitive permission from a general role or wildcard.
            return $this->isAdministrator() || $this->permissions()->where('key',$key)->exists();
        }
        if ($key === \App\Support\MessengerAccess::PERMISSION) {
            return \App\Support\MessengerAccess::allows($this);
        }

        if (\App\Support\SensitiveAccess::deniesPermission($this, $key)) {
            return false;
        }
        if (($queue = SalesQueueAccess::permission($this, $key)) !== null) {
            return $queue;
        }
        // Catalog export is a standard capability for every active ERP account.
        // Page access and unrelated write/price permissions remain separate.
        if ($key === 'products.export' && $this->is_active && $this->can_access_erp) {
            return true;
        }
        if ($this->hasAnyRole(PermissionCatalog::administratorRoles())) {
            return true;
        }

        if ($this->relationLoaded('permissions') && $this->permissions->contains('key', $key)) {
            return true;
        }

        if (! $this->relationLoaded('permissions') && $this->permissions()->where('key', $key)->exists()) {
            return true;
        }

        if (method_exists($this, 'getAllPermissions') && $this->getAllPermissions()->contains('key', $key)) {
            return true;
        }

        if (method_exists($this, 'hasPermissionTo')) {
            foreach ([$key, '*'] as $permissionName) {
                try {
                    if ($this->hasPermissionTo($permissionName, 'web')) {
                        return true;
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        return false;
    }

    /** Administrators have complete page access without acquiring Super Admin identity. */
    public function isAdministrator(): bool
    {
        return $this->hasAnyRole(PermissionCatalog::administratorRoles());
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasAnyRole(PermissionCatalog::superAdminRoles());
    }
}
