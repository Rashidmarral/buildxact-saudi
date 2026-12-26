<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An opt-in group of companies whose owners agreed to share summary
 * financial totals with the group's owner company, for a consolidated
 * report. Joining needs the group's code entered by the joining company's
 * own owner; leaving is always possible. No per-company data is exposed
 * beyond account-type totals.
 */
class CompanyGroup extends Model
{
    protected $fillable = ['name', 'join_code', 'owner_company_id'];

    public function ownerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'owner_company_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(Company::class, 'company_group_id');
    }
}
