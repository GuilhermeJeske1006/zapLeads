<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Notifications\Notifiable;
use Laravel\Cashier\Billable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, Billable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'onboarding_completed_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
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
            'onboarding_completed_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'is_master_admin' => 'boolean',
        ];
    }

    public function empresa(): HasOne
    {
        return $this->hasOne(Empresa::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(EmpresaUser::class);
    }

    public function empresas(): BelongsToMany
    {
        return $this->belongsToMany(Empresa::class, 'empresa_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    /** Primary empresa: legacy 1:1 owner link first, else the first authorized membership. */
    public function resolvedEmpresa(): ?Empresa
    {
        return $this->empresa ?? $this->empresas()->orderBy('empresa_users.id')->first();
    }

    /** @return \Illuminate\Support\Collection<int, Empresa> All authorized empresas (legacy owner + memberships). */
    public function accessibleEmpresas(): \Illuminate\Support\Collection
    {
        $list = $this->empresas()->orderBy('empresas.nome')->get();
        if ($this->empresa && !$list->contains('id', $this->empresa->id)) {
            $list->prepend($this->empresa);
        }

        return $list->values();
    }

    public function belongsToEmpresa(Empresa|int $empresa): bool
    {
        $empresaId = $empresa instanceof Empresa ? (int) $empresa->id : $empresa;
        if ($empresaId <= 0) {
            return false;
        }

        if ((int) ($this->empresa?->id ?? 0) === $empresaId) {
            return true;
        }

        return $this->memberships()->where('empresa_id', $empresaId)->exists();
    }

    public function roleIn(Empresa|int $empresa): ?string
    {
        $empresaId = $empresa instanceof Empresa ? (int) $empresa->id : $empresa;
        if ($empresaId <= 0) {
            return null;
        }

        $role = $this->memberships()->where('empresa_id', $empresaId)->value('role');
        if ($role !== null) {
            return (string) $role;
        }

        return (int) ($this->empresa?->id ?? 0) === $empresaId ? EmpresaUser::ROLE_OWNER : null;
    }

    public function isMasterAdmin(): bool
    {
        return (bool) $this->is_master_admin;
    }

    public function brandMemberships(): HasMany
    {
        return $this->hasMany(BrandUser::class);
    }

    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(Brand::class, 'brand_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function isBrandAdmin(Brand|int|null $brand = null): bool
    {
        $query = $this->brandMemberships()->where('role', BrandUser::ROLE_ADMIN);
        if ($brand !== null) {
            $brandId = $brand instanceof Brand ? (int) $brand->id : $brand;
            $query->where('brand_id', $brandId);
        }

        return $query->exists();
    }

    /** @return list<int> */
    public function managedBrandIds(): array
    {
        return $this->brandMemberships()
            ->where('role', BrandUser::ROLE_ADMIN)
            ->pluck('brand_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
