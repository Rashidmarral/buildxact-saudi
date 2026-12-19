<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One branch-to-branch move of a fixed asset (history only; the asset's own branch_id is the current branch). */
class FixedAssetTransfer extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'fixed_asset_id', 'from_branch_id', 'to_branch_id', 'transferred_at', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['transferred_at' => 'date'];
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }
}
