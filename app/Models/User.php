<?php

namespace App\Models;

use App\Enums\StaffPermission;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'is_owner',
        'permissions',
        'last_branch_id',
        'phone',
        'doctor_id',
        'locale',
        'is_active',
        'can_access_reports',
    ];

    /** Abilities nobody but the doctor holds, whatever was granted. */
    public const OWNER_ONLY_ABILITIES = ['team.manage'];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_owner' => 'boolean',
            'permissions' => 'array',
            'is_active' => 'boolean',
            'can_access_reports' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // An account made owner (or no longer one) is so at every clinic it is
        // linked to; the admin user form then narrows it per clinic.
        static::updated(function (self $user): void {
            if ($user->wasChanged('is_owner')) {
                $user->clinics()->newPivotQuery()->update(['is_owner' => (bool) $user->is_owner]);
            }
        });
    }

    /** @return BelongsToMany<Clinic, $this> */
    public function clinics(): BelongsToMany
    {
        return $this->belongsToMany(Clinic::class)
            ->using(ClinicUser::class)
            ->withPivot('id', 'is_owner')
            ->withTimestamps();
    }

    /**
     * Which of its clinics this login owns: all of them for an owner unless
     * `$owned` names some (the admin user form, for a login with several);
     * none for anyone else.
     *
     * @param  list<int|string>|null  $owned
     */
    public function syncOwnership(?array $owned = null): void
    {
        $owned = $owned === null ? null : array_map('intval', $owned);

        foreach ($this->clinics()->pluck('clinics.id') as $clinicId) {
            $this->clinics()->updateExistingPivot($clinicId, [
                'is_owner' => $this->is_owner && ($owned === null || in_array((int) $clinicId, $owned, true)),
            ]);
        }
    }

    /**
     * The clinics that are this owner's — of all those the login is linked
     * to — and are on. What the doctor's dashboard reads.
     *
     * @return BelongsToMany<Clinic, $this>
     */
    public function ownedClinics(): BelongsToMany
    {
        return $this->clinics()
            ->wherePivot('is_owner', true)
            ->where('clinics.is_active', true);
    }

    /**
     * The branches a team member is assigned to (ELA-17). The doctor works at
     * every branch without being listed here; use accessibleBranches().
     *
     * @return BelongsToMany<Branch, $this>
     */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class)->withTimestamps();
    }

    /**
     * The branches this account may work at, active ones first. The doctor
     * may use all of them; a team member only the assigned ones. Inactive
     * branches stay in: their existing bookings still need running.
     *
     * @return Collection<int, Branch>
     */
    public function accessibleBranches(Clinic $clinic): Collection
    {
        $query = $clinic->branches()->reorder()
            ->orderByDesc('is_active')
            ->orderBy('sort_order')
            ->orderBy('id');

        if (! $this->isOwner()) {
            $query->whereIn('branches.id', $this->branches()->select('branches.id'));
        }

        return $query->get();
    }

    /**
     * Drops assignments that give nothing: branches of clinics this account
     * no longer belongs to, or every one once it is the doctor.
     */
    public function pruneBranches(): void
    {
        $stale = $this->isOwner()
            ? $this->branches()->pluck('branches.id')
            : $this->branches()->whereNotIn('branches.clinic_id', $this->clinics()->select('clinics.id'))->pluck('branches.id');

        if ($stale->isNotEmpty()) {
            $this->branches()->detach($stale->all());
        }
    }

    public function canUseBranch(Branch $branch): bool
    {
        // Both: an assignment left over from a clinic the account has since
        // left gives nothing.
        return $this->belongsToClinic($branch->clinic_id)
            && ($this->isOwner() || $this->branches()->whereKey($branch->id)->exists());
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /**
     * The clinic the app opens: the first the login was linked to, as always —
     * unless that one is switched off and another is on, which it opens then.
     * The same one every time for a login linked to several.
     */
    public function activeClinic(): ?Clinic
    {
        return $this->relationLoaded('clinics')
            ? $this->clinics->sortBy(fn (Clinic $c) => [$c->is_active ? 0 : 1, (int) $c->pivot->id])->first()
            : $this->clinics()->reorder()->orderByDesc('clinics.is_active')->orderBy('clinic_user.id')->first();
    }

    public function activeClinicId(): ?int
    {
        return $this->activeClinic()?->id;
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === UserRole::SUPER_ADMIN;
    }

    /**
     * The doctor: every ability, at every branch (ELA-17).
     */
    public function isOwner(): bool
    {
        return $this->role === UserRole::CLINIC && $this->is_owner;
    }

    /**
     * A team member who is not the doctor. Does the daily work, plus whatever
     * extra the doctor granted (StaffPermission).
     */
    public function isSecretary(): bool
    {
        return $this->role === UserRole::CLINIC && ! $this->is_owner;
    }

    public function hasPermission(StaffPermission $permission): bool
    {
        return $this->isOwner()
            || in_array($permission->value, $this->permissions ?? [], true);
    }

    /**
     * Whether the account may use this ability now.
     *
     * The role says which abilities exist for it at all. On top of that, an
     * ability that is also a StaffPermission is the doctor's unless granted.
     */
    public function hasAbility(string $ability): bool
    {
        if (! $this->is_active || ! $this->role->can($ability)) {
            return false;
        }

        // Managing the team stays with the doctor: it is how permissions are
        // handed out, so it can't be one of them.
        if (in_array($ability, self::OWNER_ONLY_ABILITIES, true)) {
            return $this->isOwner();
        }

        $permission = StaffPermission::tryFrom($ability);

        return $permission === null || $this->hasPermission($permission);
    }

    /**
     * Every ability this account can use right now, for clients that hide
     * what the account can't do.
     *
     * @return list<string>
     */
    public function effectiveAbilities(): array
    {
        return array_values(array_filter(
            $this->role->abilities(),
            fn (string $ability): bool => $this->hasAbility($ability),
        ));
    }

    public function belongsToClinic(int $clinicId): bool
    {
        return $this->clinics()->whereKey($clinicId)->exists();
    }

    /**
     * Filament panel access: the operator's `admin` panel to super admins
     * (SPEC §2); the `doctor` dashboard to a clinic's owner with a clinic of
     * their own that is on.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        // The doctor's dashboard: an owner with at least one clinic of their
        // own that is on.
        if ($panel->getId() === 'doctor') {
            return $this->isOwner() && $this->ownedClinics()->exists();
        }

        return $this->role->usesPanel();
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<self> $query */
    public function scopeRole(Builder $query, UserRole $role): void
    {
        $query->where('role', $role);
    }
}
