<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * A team member tied to one branch sees only that branch's documents. Owners
 * and anyone not tied to a branch are unrestricted, as are background jobs
 * (no signed-in user). Documents with no branch are visible to unrestricted
 * users only.
 */
trait RestrictedToUserBranch
{
    public static function bootRestrictedToUserBranch(): void
    {
        static::addGlobalScope('user_branch', function (Builder $builder) {
            $user = Auth::user();

            if ($user && $user->branch_id && $user->company_id && $user->role !== 'owner') {
                $builder->where($builder->getModel()->getTable().'.branch_id', $user->branch_id);
            }
        });
    }
}
