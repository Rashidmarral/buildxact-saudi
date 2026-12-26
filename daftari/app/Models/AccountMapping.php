<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountMapping extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'key', 'account_id'];

    /**
     * Every business key the ledger posting service (LedgerPostingService)
     * looks up by name, and the system-account code it defaults to. Labels
     * mirror the "Account Mappings" section wording.
     *
     * allowed_type is derived from that same default account's own type in
     * Account::systemAccounts() — a single source of truth, rather than a
     * second hardcoded type list that could silently drift out of sync —
     * and is what AccountController::updateMapping() enforces (commercial
     * audit finding A4: previously any account of any type, including an
     * inactive one, could be pointed at any semantic key — e.g. mapping
     * VAT Output, which the posting engine credits as a liability, to an
     * expense account, corrupting every report built on account type).
     */
    public static function catalog(): array
    {
        $entries = [
            'ACCOUNTS_PAYABLE' => ['label' => 'Accounts payable (suppliers)', 'default_code' => '2000'],
            'ACCOUNTS_RECEIVABLE' => ['label' => 'Accounts receivable (customers)', 'default_code' => '1200'],
            'AR_RETENTION' => ['label' => 'AR — retention', 'default_code' => '1250'],
            'CARD_PROCESSING_FEE_EXPENSE' => ['label' => 'Bank & card processing fees', 'default_code' => '5180'],
            'EMPLOYEE_ADVANCES' => ['label' => 'Due from employees (advances)', 'default_code' => '1260'],
            'CHEQUES_RECEIVED_HOLDING' => ['label' => 'Cheques received (under collection)', 'default_code' => '1270'],
            'CHEQUES_ISSUED_HOLDING' => ['label' => 'Cheques issued (outstanding)', 'default_code' => '2240'],
            'DEFAULT_BANK' => ['label' => 'Default bank', 'default_code' => '1100'],
            'DEFAULT_CASH' => ['label' => 'Default cash', 'default_code' => '1000'],
            'ACCUMULATED_DEPRECIATION_DEFAULT' => ['label' => 'Accumulated depreciation (default)', 'default_code' => '1550'],
            'DEPRECIATION_EXPENSE_DEFAULT' => ['label' => 'Depreciation expense (default)', 'default_code' => '5150'],
            'FIXED_ASSETS_DEFAULT' => ['label' => 'Fixed assets (default)', 'default_code' => '1500'],
            'CASH_SHORTAGE_DEFAULT' => ['label' => 'Cash shortage (default)', 'default_code' => '9300'],
            'COGS_DEFAULT' => ['label' => 'Cost of goods sold (default)', 'default_code' => '5000'],
            'CUSTOMS_PAYABLE' => ['label' => 'Customs payable', 'default_code' => '2150'],
            'FX_GAINS' => ['label' => 'FX gains', 'default_code' => '9100'],
            'FX_LOSSES' => ['label' => 'FX losses', 'default_code' => '9200'],
            'INVENTORY_ADJUSTMENT' => ['label' => 'Inventory adjustment', 'default_code' => '5200'],
            'PURCHASE_PRICE_VARIANCE' => ['label' => 'Purchase price variance (standard costing)', 'default_code' => '5210'],
            'INVENTORY_ASSET' => ['label' => 'Inventory asset', 'default_code' => '1400'],
            'INTERNAL_COST_RECOVERY' => ['label' => 'Internal cost recovery (project cost allocation)', 'default_code' => '5950'],
            'DEFAULT_OPERATING_EXPENSES' => ['label' => 'Default operating expenses', 'default_code' => '5100'],
            'OTHER_INCOME_DEFAULT' => ['label' => 'Other income (default)', 'default_code' => '4200'],
            'SALARY_EXPENSE' => ['label' => 'Salaries & wages expense', 'default_code' => '5350'],
            'GOSI_EXPENSE' => ['label' => 'GOSI expense (employer share)', 'default_code' => '5360'],
            'GOSI_PAYABLE' => ['label' => 'GOSI payable', 'default_code' => '2260'],
            'SALARIES_PAYABLE' => ['label' => 'Salaries payable', 'default_code' => '2270'],
            'PAYROLL_DEDUCTIONS_PAYABLE' => ['label' => 'Other payroll deductions payable', 'default_code' => '2290'],
            'EOS_EXPENSE' => ['label' => 'End-of-service expense', 'default_code' => '5370'],
            'EOS_PROVISION' => ['label' => 'End-of-service provision', 'default_code' => '2280'],
            'POS_CARD_CLEARING' => ['label' => 'POS card clearing', 'default_code' => '1150'],
            'RETENTION_PAYABLE' => ['label' => 'Retention payable', 'default_code' => '2200'],
            'WHT_PAYABLE' => ['label' => 'Withholding tax payable', 'default_code' => '2250'],
            'ROUNDING' => ['label' => 'Rounding', 'default_code' => '9000'],
            'DEFAULT_SALES_DISCOUNTS' => ['label' => 'Default sales discounts', 'default_code' => '4100'],
            'SALES_RETURNS_DEFAULT' => ['label' => 'Sales returns (default)', 'default_code' => '4150'],
            'DEFAULT_SALES_REVENUE' => ['label' => 'Default sales revenue', 'default_code' => '4000'],
            'VAT_INPUT' => ['label' => 'VAT input (recoverable)', 'default_code' => '1300'],
            'VAT_INPUT_IMPORTS' => ['label' => 'VAT input — imports', 'default_code' => '1310'],
            'VAT_OUTPUT' => ['label' => 'VAT output (payable)', 'default_code' => '2100'],
            'VAT_OUTPUT_RCM' => ['label' => 'VAT output — reverse charge', 'default_code' => '2110'],
            'ZAKAT_TAX_DEFAULT' => ['label' => 'Zakat / income tax (default)', 'default_code' => '5300'],
        ];

        $typeByCode = collect(Account::systemAccounts())->pluck('type', 'code');

        foreach ($entries as $key => &$meta) {
            $meta['allowed_type'] = $typeByCode[$meta['default_code']] ?? null;
        }

        return $entries;
    }

    public static function seedDefaults(int $companyId): void
    {
        $accountsByCode = Account::withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->pluck('id', 'code');

        foreach (self::catalog() as $key => $meta) {
            $accountId = $accountsByCode[$meta['default_code']] ?? null;

            if (! $accountId) {
                continue;
            }

            self::withoutGlobalScope('company')->firstOrCreate(
                ['company_id' => $companyId, 'key' => $key],
                ['account_id' => $accountId]
            );
        }
    }

    /**
     * Keys a branch can override (see account_mapping_branch_overrides) —
     * the Sales/Purchases document postings that already carry their own
     * branch_id (Invoice, CreditNote, DebitNote, Bill), matching the
     * "بيع"/"المشتريات" sections of Hamly's own per-location mapping
     * screen. Every other key only has one, company-wide meaning (e.g.
     * payroll, fixed assets) and isn't exposed for branch override.
     *
     * ACCOUNTS_RECEIVABLE/ACCOUNTS_PAYABLE are deliberately NOT in this
     * list, even though LedgerPostingService::account() would honor a
     * branch override for them exactly like it does for AR_RETENTION — the
     * branch-mappings settings page would be promising something it can't
     * deliver. Every real Invoice/Bill always has a client/supplier
     * (client_id/supplier_id are NOT NULL), and
     * receivableAccount()/payableAccount() always route to that party's
     * own dedicated sub-account (Client::glAccount()/Supplier::glAccount())
     * before ever consulting this mapping — a sub-account built once,
     * forever, off the company-wide default, with no branch concept of
     * its own (Client/Supplier carry no branch_id). So a branch-specific
     * AR/AP override set here would have zero observable effect on
     * essentially every document the settings page's own copy says it
     * covers. Giving each party a per-branch sub-account would be a real
     * feature in its own right (and a bigger architectural change on top
     * of the deliberate one-sub-account-per-party design), not a one-line
     * fix — so it's left out rather than silently broken.
     */
    public static function branchOverridableKeys(): array
    {
        return [
            'DEFAULT_SALES_REVENUE', 'AR_RETENTION', 'VAT_OUTPUT',
            'DEFAULT_SALES_DISCOUNTS', 'SALES_RETURNS_DEFAULT',
            'DEFAULT_OPERATING_EXPENSES', 'VAT_INPUT',
        ];
    }

    /**
     * Resolve a business key to the company's currently-mapped account,
     * falling back to the system account at its default code if the
     * mapping row is somehow missing (e.g. seeded before this key existed).
     *
     * $branchId, when given, checks that branch's own override first (see
     * account_mapping_branch_overrides and branchOverridableKeys()) —
     * Hamly's own per-location mapping screen falls back to the
     * company-wide default for any field the branch leaves unset, which
     * this mirrors exactly rather than requiring every branch to map
     * every key from scratch.
     */
    public static function resolve(int $companyId, string $key, ?int $branchId = null): ?Account
    {
        if ($branchId) {
            $override = AccountMappingBranchOverride::withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->where('key', $key)
                ->first();

            if ($override && $override->account?->is_active) {
                return $override->account;
            }
        }

        $mapping = self::withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('key', $key)
            ->first();

        if ($mapping) {
            return $mapping->account;
        }

        $defaultCode = self::catalog()[$key]['default_code'] ?? null;

        return $defaultCode
            ? Account::withoutGlobalScope('company')->where('company_id', $companyId)->where('code', $defaultCode)->first()
            : null;
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
