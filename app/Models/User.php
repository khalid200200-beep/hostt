<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'locale',
        'ui_mode',
        'is_super_admin',
        'status',
        'current_tenant_id',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
        ];
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_members')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMember::class);
    }

    public function currentTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'current_tenant_id');
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin && $this->status === 'active';
    }

    public function belongsToTenant(string $tenantId): bool
    {
        return $this->memberships()->where('tenant_id', $tenantId)->exists();
    }

    public function roleInTenant(string $tenantId): ?string
    {
        return $this->memberships()
            ->where('tenant_id', $tenantId)
            ->value('role');
    }

    public function resolveActiveTenant(): ?Tenant
    {
        if ($this->current_tenant_id) {
            $tenant = Tenant::query()
                ->where('id', $this->current_tenant_id)
                ->whereHas('members', fn ($q) => $q->where('user_id', $this->id))
                ->first();
            if ($tenant) {
                return $tenant;
            }
        }

        return $this->tenants()->first();
    }
}
