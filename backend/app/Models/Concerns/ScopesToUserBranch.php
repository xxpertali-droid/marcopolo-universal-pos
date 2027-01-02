<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Branch isolation for branch-tagged models.
 *
 * Every query on a model using this trait is limited to the authenticated
 * user's branch when that user is branch-restricted (see
 * User::scopedBranchId()). Super owners and users without a branch assignment
 * keep all-branches access. Unauthenticated contexts (seeders, console,
 * queued jobs) are not filtered.
 *
 * The model's column defaults to `branch_id`; models with two branch columns
 * (stock transfers) override scopeToBranch().
 */
trait ScopesToUserBranch
{
    protected static function bootScopesToUserBranch(): void
    {
        static::addGlobalScope('user_branch', function (Builder $builder) {
            $user = auth()->user();
            if (! $user instanceof User) {
                return;
            }

            $branchId = $user->scopedBranchId();
            if ($branchId === null) {
                return;
            }

            static::scopeToBranch($builder, $branchId);
        });
    }

    /**
     * Apply the branch restriction to a query for a branch-restricted user.
     */
    public static function scopeToBranch(Builder $builder, int $branchId): void
    {
        $builder->where($builder->getModel()->qualifyColumn('branch_id'), $branchId);
    }
}
