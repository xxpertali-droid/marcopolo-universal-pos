<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'employee_code',
        'designation',
        'is_pharmacist',
        'pharmacist_license',
        'hire_date',
        'base_salary',
        'commission_rate',
        'password',
        'role',
        'status',
        'branch_id',
        'business_type',
        'locale',
        'avatar',
        'notification_prefs',
    ];

    protected $appends = ['avatar_url'];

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
            'notification_prefs' => 'array',
            'hire_date' => 'date',
            'base_salary' => 'decimal:2',
            'commission_rate' => 'decimal:2',
            'is_pharmacist' => 'boolean',
        ];
    }

    public function addresses()
    {
        return $this->hasMany(Address::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function ordersAsCustomer()
    {
        return $this->hasMany(Order::class, 'customer_id');
    }

    public function restaurant()
    {
        return $this->hasOne(Restaurant::class, 'owner_id');
    }

    public function rider()
    {
        return $this->hasOne(Rider::class);
    }

    public function deliveriesAsRider()
    {
        return $this->hasManyThrough(Delivery::class, Rider::class);
    }

    /**
     * POS orders rung up by this user (cashier/admin).
     */
    public function posOrders()
    {
        return $this->hasMany(PosOrder::class, 'user_id');
    }

    /**
     * Whether this user holds the super_owner role (the platform owner).
     */
    public function isSuperOwner(): bool
    {
        return $this->role === 'super_owner';
    }

    /**
     * Whether this user's role ranks at or above admin (admin, super_owner).
     *
     * Hierarchy-aware, so a super_owner also passes every admin check (see
     * App\Support\RoleHierarchy). This is the single source of truth for
     * "is an administrator" checks — never compare `role === 'admin'` directly.
     */
    public function isAdmin(): bool
    {
        return \App\Support\RoleHierarchy::satisfies($this->role, 'admin');
    }

    /**
     * Whether this user's role ranks at or above cashier (cashier, staff,
     * manager, admin, super_owner).
     */
    public function isCashier(): bool
    {
        return \App\Support\RoleHierarchy::satisfies($this->role, 'cashier');
    }

    /**
     * Whether this user may act on behalf of the given minimum role
     * (e.g. $user->canActAs('manager')). Thin wrapper over RoleHierarchy.
     */
    public function canActAs(string $role): bool
    {
        return \App\Support\RoleHierarchy::satisfies($this->role, $role);
    }

    /**
     * Whether this user has "All Branches" access.
     *
     * Single source of truth for branch scope:
     *  - the Super Owner always retains platform-wide (all branches) access;
     *  - a user assigned to a branch (users.branch_id) is restricted to it
     *    (cashiers, managers, branch admins, ...);
     *  - a user without a branch assignment (legacy / head-office accounts)
     *    keeps the pre-branch-isolation behaviour of seeing every branch.
     */
    public function canAccessAllBranches(): bool
    {
        return $this->isSuperOwner() || $this->branch_id === null;
    }

    /**
     * The branch id every branch-scoped query must be limited to, or null when
     * this user may see all branches.
     */
    public function scopedBranchId(): ?int
    {
        return $this->canAccessAllBranches() ? null : (int) $this->branch_id;
    }

    /**
     * Whether this user may read or act on a record tagged with $branchId.
     * Untagged (null) records belong to head office and are not visible to a
     * branch-restricted user.
     */
    public function canAccessBranch(?int $branchId): bool
    {
        if ($this->canAccessAllBranches()) {
            return true;
        }

        return $branchId !== null && (int) $branchId === (int) $this->branch_id;
    }

    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar ? asset('storage/'.$this->avatar) : null;
    }
}
