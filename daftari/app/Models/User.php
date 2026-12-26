<?php

namespace App\Models;

use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmailContract
{
    use HasApiTokens, HasFactory, MustVerifyEmail, Notifiable;

    // Deliberately does NOT use BelongsToCompany: that trait's global scope
    // calls Auth::user(), and resolving Auth::user() itself queries this
    // model — applying the scope here causes infinite recursion. Team
    // routes scope User queries manually instead (see TeamController).

    /** The branch new documents are filed under: the user's own, else the company default. */
    public function documentBranchId(): ?int
    {
        return $this->branch_id ?: $this->company?->default_branch_id;
    }

    protected static function booted(): void
    {
        // Every way a password changes (settings, reset, invite, admin)
        // restarts the clock the company's password expiry counts from.
        static::saving(function (self $user) {
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();
            }
        });
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'email',
        'phone',
        'job_title',
        'password',
        'role',
        'status',
        // Only ever written server-side (see TeamInviteController::accept())
        // when a signed link already proved control of the address — never
        // sourced from raw, unvalidated request input.
        'email_verified_at',
        // Same rule: only ever set by TwoFactorController after verifying
        // a real TOTP code, never from raw request input.
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_last_totp_step',
        'notification_preferences',
        'dashboard_hidden',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Stamps the sign-in time without touching updated_at or firing model
     * events — it's bookkeeping, not an edit to the account.
     */
    public function recordLogin(): void
    {
        static::query()->whereKey($this->getKey())->update(['last_login_at' => now()]);
        $this->last_login_at = now();
        $this->syncOriginalAttribute('last_login_at');
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'notification_preferences' => 'array',
            'dashboard_hidden' => 'array',
        ];
    }

    /**
     * Whether this user wants a notification of $category on $channel
     * ('app' = the in-app bell, 'email'). Unset preferences default to the
     * bell on and email off, so nobody's existing alerts change.
     */
    public function wantsNotification(string $category, string $channel): bool
    {
        $prefs = $this->notification_preferences ?? [];
        $default = $channel === 'app';

        return (bool) ($prefs[$category][$channel] ?? $default);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return ! is_null($this->two_factor_confirmed_at);
    }

    public function hasVerifiedPhone(): bool
    {
        return ! is_null($this->phone_verified_at);
    }

    /**
     * Whether this account still needs to complete phone verification
     * before reaching the dashboard — only true when the platform actually
     * requires it (Platform Settings → Signup) and this account hasn't
     * done it yet. Off by default, matching every other opt-in gate here.
     */
    public function needsPhoneVerification(): bool
    {
        return \App\Models\Setting::getBool('signup_require_phone_verification') && ! $this->hasVerifiedPhone();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isAdminStaff(): bool
    {
        return $this->role === 'admin_staff';
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    public function isPartner(): bool
    {
        return $this->role === 'partner';
    }

    public function partner(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Partner::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function hasPermission(string $key): bool
    {
        if ($this->holdsPermission($key)) {
            return true;
        }

        // Only approving can be delegated, and only while a delegation is running.
        return $key === 'approvals' && $this->activeDelegators()->contains(fn (User $d) => $d->holdsPermission('approvals'));
    }

    /**
     * Cost prices and margins. Open to everyone unless the company switched
     * "restrict cost visibility" on; then only the owner, the system Admin
     * role (which predates this permission, so it can't carry the key) and
     * roles granted 'view_costs' see them.
     */
    public function canViewCosts(): bool
    {
        if ($this->isSuperAdmin() || $this->isOwner() || ! $this->company?->restrict_cost_visibility) {
            return true;
        }

        return $this->holdsPermission('view_costs')
            || $this->roles->contains(fn (Role $role) => $role->is_system && $role->slug === 'admin');
    }

    /** The permission through the user's own roles only — never through a delegation. */
    public function holdsPermission(string $key): bool
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return true;
        }

        return $this->roles->contains(fn (Role $role) => $role->hasPermission($key));
    }

    /**
     * Whether the user may create, change or delete things in one module.
     * Like holdsPermission(), but a role marked view-only grants the module
     * for looking only. Owners and super admins always can.
     */
    public function canManage(string $key): bool
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return true;
        }

        $viaRole = fn (User $u) => $u->roles->contains(fn (Role $role) => $role->hasPermission($key) && ! $role->read_only);

        if ($viaRole($this)) {
            return true;
        }

        // Approving can be delegated, exactly as in hasPermission().
        return $key === 'approvals' && $this->activeDelegators()->contains(fn (User $d) => $d->isOwner() || $viaRole($d));
    }

    /** True when every role the user holds is view-only (and they are not an owner or admin). */
    public function isViewOnly(): bool
    {
        if ($this->isSuperAdmin() || $this->isOwner() || $this->isAdminStaff()) {
            return false;
        }

        return $this->roles->isNotEmpty() && $this->roles->every(fn (Role $role) => $role->read_only);
    }

    /** Whether the user holds a role, or is covering for someone who does (approval chain steps). */
    public function holdsRole(?int $roleId): bool
    {
        if ($roleId === null) {
            return false;
        }

        return $this->roles->contains('id', $roleId)
            || $this->activeDelegators()->contains(fn (User $d) => $d->isOwner() || $d->roles->contains('id', $roleId));
    }

    /** @var \Illuminate\Support\Collection<int, User>|null */
    private ?\Illuminate\Support\Collection $delegatorsToday = null;

    /** Users who are, today, letting this user approve in their place. */
    public function activeDelegators(): \Illuminate\Support\Collection
    {
        if ($this->delegatorsToday === null) {
            $this->delegatorsToday = $this->company_id === null ? collect() : User::query()
                ->whereIn('id', ApprovalDelegation::withoutGlobalScopes()
                    ->where('company_id', $this->company_id)->where('delegate_id', $this->id)
                    ->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today())
                    ->pluck('delegator_id'))
                ->where('company_id', $this->company_id)->where('status', 'active')
                ->with('roles')->get();
        }

        return $this->delegatorsToday;
    }

    /**
     * Every permission key this user actually holds through any of
     * their own roles — the "can't grant what you don't have" bound
     * RoleController needs: holding 'members_roles' lets a user edit
     * any custom role's permission list, but that must never let them
     * grant a role a permission they don't themselves hold, or a
     * "Team Lead" role scoped to members_roles alone could grant
     * itself every permission in the catalog. An owner/super admin
     * holds everything, matching hasPermission()'s own short-circuit.
     *
     * @return array<string>
     */
    public function effectivePermissions(): array
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return \App\Support\Permissions::keys();
        }

        return $this->roles->flatMap(fn (Role $role) => $role->permissions ?? [])->unique()->values()->all();
    }

    public function adminRoles(): BelongsToMany
    {
        return $this->belongsToMany(AdminRole::class, 'admin_role_user');
    }

    /**
     * Platform-level permission check for the admin panel. super_admin
     * always bypasses; admin_staff users need the key granted through one
     * of their assigned AdminRoles, at the requested $level. Never true
     * for company users.
     *
     * $level 'view' (default) is satisfied by either a full grant or a
     * view-only grant; $level 'manage' requires a full grant — see
     * AdminRole::hasPermission()/hasManagePermission() for why (security
     * audit finding CRIT-04).
     */
    public function hasAdminPermission(string $key, string $level = 'view'): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if (! $this->isAdminStaff()) {
            return false;
        }

        return $this->adminRoles->contains(fn (AdminRole $role) => $level === 'manage'
            ? $role->hasManagePermission($key)
            : $role->hasPermission($key));
    }
}
