<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'code', 'name', 'name_ar', 'cr_number', 'logo_path',
        'street_name', 'building_number', 'district', 'city', 'state',
        'country', 'postal_code', 'phone', 'email', 'invoice_prefix', 'next_invoice_number',
    ];

    protected static function booted(): void
    {
        static::creating(function (Branch $branch) {
            if (empty($branch->code) && $branch->company_id) {
                $branch->code = static::generateCode($branch->company_id);
            }
        });
    }

    public static function generateCode(int $companyId): string
    {
        do {
            $code = 'BR-'.random_int(100000, 999999);
        } while (static::withoutGlobalScopes()->where('company_id', $companyId)->where('code', $code)->exists());

        return $code;
    }

    /**
     * Next invoice number in this branch's own series, e.g. INV-RUH-00001.
     * The counter row is locked while it is read and bumped, so two requests
     * can't be handed the same number; a number already on a document is skipped.
     */
    public function nextInvoiceNumber(Company $company): string
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($company) {
            do {
                $current = (int) static::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->value('next_invoice_number');
                static::withoutGlobalScopes()->whereKey($this->id)->update(['next_invoice_number' => $current + 1]);
                $number = $company->invoice_prefix.'-'.$this->invoice_prefix.'-'.str_pad((string) max($current, 1), 5, '0', STR_PAD_LEFT);
            } while (Invoice::withTrashed()->where('company_id', $company->id)->where('invoice_number', $number)->exists());

            $this->next_invoice_number = $current + 1;

            return $number;
        });
    }

    public function accountMappingOverrides(): HasMany
    {
        return $this->hasMany(AccountMappingBranchOverride::class);
    }

    public function fullAddress(): string
    {
        return collect([
            $this->building_number, $this->street_name, $this->district,
            $this->city, $this->state, $this->postal_code, $this->country,
        ])->filter()->implode(', ');
    }
}
