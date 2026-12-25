<?php

namespace App\Models;

use App\Services\Limits\UsageLimitService;
use App\Support\LimitRegistry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;

class Company extends Model
{
    /**
     * Top-level ZATCA integration switch (see the add_zatca_integration_
     * mode_to_companies_table migration): 'disabled' turns off even the
     * always-on Phase 1 QR; 'phase1' is the historical default (QR on
     * every invoice, no ZATCA API calls); 'phase2' is required for the
     * onboarding wizard and any real clearance/reporting submission —
     * see isZatcaOnboarded(), the single choke point every sync path
     * (jobs, ZatcaSyncService, the scheduled command) already goes
     * through.
     */
    public const ZATCA_MODE_DISABLED = 'disabled';

    public const ZATCA_MODE_PHASE1 = 'phase1';

    public const ZATCA_MODE_PHASE2 = 'phase2';

    public const ZATCA_MODES = [self::ZATCA_MODE_DISABLED, self::ZATCA_MODE_PHASE1, self::ZATCA_MODE_PHASE2];

    /**
     * How a line's vat_amount/line_total rounds to the currency's decimal
     * places (see Money::roundWithMode()) — 'half_up' matches plain
     * round()'s own default behaviour, so it's both the column default
     * and every existing company's (and test's) unchanged prior
     * behaviour.
     */
    public const COSTING_METHODS = ['standard', 'weighted_average', 'fifo'];

    public const ROUNDING_MODES = ['half_up', 'half_even', 'always_up', 'always_down'];

    protected $fillable = [
        'name', 'name_ar', 'organization_size', 'industry', 'slug', 'vat_number', 'cr_number', 'address', 'city',
        'building_number', 'street_name', 'district', 'postal_code', 'additional_number', 'short_address',
        'pos_receipt_paper_width', 'pos_auto_print_receipt',
        'sku_prefix', 'sku_auto_generate', 'sku_next_number', 'barcode_length',
        'phone', 'email', 'logo_path', 'favicon_path', 'stamp_path', 'stamp_size', 'invoice_prefix', 'next_invoice_number',
        'credit_note_prefix', 'next_credit_note_number',
        'debit_note_prefix', 'next_debit_note_number',
        'purchase_return_prefix', 'next_purchase_return_number',
        'subcontractor_deduction_prefix', 'next_subcontractor_deduction_number',
        'quotation_prefix', 'next_quotation_number', 'proforma_prefix', 'next_proforma_number',
        'receipt_prefix', 'next_receipt_number', 'payment_voucher_prefix', 'next_payment_voucher_number',
        'bill_prefix', 'next_bill_number', 'po_prefix', 'next_po_number', 'pr_prefix', 'next_pr_number',
        'change_order_prefix', 'next_change_order_number', 'wo_prefix', 'next_wo_number',
        'currency', 'locale', 'timezone', 'date_format', 'time_format', 'fiscal_year_start', 'books_start_date', 'document_numbering_resets_yearly',
        'status', 'is_demo', 'trial_ends_at', 'default_branch_id',
        'default_bank_account_id', 'alternative_seller_id_type', 'alternative_seller_id',
        'primary_customer_type', 'negative_number_format', 'rounding_mode',
        'vat_makes_exempt_supplies', 'vat_recovery_percentage', 'vat_filing_frequency', 'vat_reminder_sent_for', 'employee_doc_reminder_sent_at',
        'po_approval_threshold', 'expense_approval_threshold', 'accounting_lock_date', 'staff_lock_date',
        'fx_revaluation_reminder_sent_for', 'last_anomaly_alert_sent_at',
        'invoice_approval_threshold', 'quotation_approval_threshold', 'manual_journal_approval_threshold',
        'payment_voucher_approval_threshold', 'receipt_voucher_approval_threshold', 'bill_approval_threshold', 'invoice_dunning_enabled',
        'cost_center_required_on_sales', 'cost_center_required_on_expenses', 'cost_center_scope',
        'financial_statements_auto_email_enabled', 'financial_statements_last_sent_period',
        'default_payment_terms_days', 'company_group_id',
        'price_lists_enabled', 'inventory_ppv_enabled', 'vat_filed_period_policy', 'warn_below_cost', 'restrict_cost_visibility', 'require_void_reason', 'mark_reprints_as_copy', 'password_min_length', 'password_require_complexity', 'password_expiry_days', 'require_two_factor', 'two_factor_enforce_from', 'idle_timeout_minutes', 'branch_document_numbering', 'customer_po_enabled', 'item_expense_accounts_enabled', 'delivery_from_orders_enabled', 'max_discount_enabled', 'max_discount_percent', 'client_default_discount_enabled', 'early_payment_discount_enabled', 'due_reminder_enabled', 'due_reminder_days', 'quotation_expiry_reminder_enabled', 'quotation_expiry_reminder_days', 'quotation_expiry_reminder_email_client', 'duplicate_bill_guard', 'payment_receipt_email', 'new_device_alert', 'auto_exchange_rates', 'mileage_rate', 'per_diem_rate', 'early_discount_percent', 'early_discount_days', 'stock_control', 'ip_allowlist', 'line_discounts_enabled', 'show_payment_terms', 'goods_receipts_enabled', 'overtime_multiplier', 'rounding_tolerance', 'inventory_costing_method', 'auto_statements_enabled', 'auto_statements_day', 'supplier_portal_enabled', 'nitaqat_thresholds', 'late_fee_enabled', 'late_fee_type', 'late_fee_value', 'late_fee_grace_days', 'late_fee_vat_rate',
        'zatca_environment', 'zatca_expiry_reminded_for', 'zatca_sync_frequency', 'zatca_sync_b2b', 'zatca_sync_b2c', 'zatca_integration_mode',
        'zatca_onboarding_status', 'zatca_egs_serial', 'zatca_common_name', 'zatca_organization_unit_name',
        'zatca_business_category', 'zatca_csr', 'zatca_private_key',
        'zatca_compliance_request_id', 'zatca_compliance_csid', 'zatca_compliance_secret',
        'zatca_production_request_id', 'zatca_production_csid', 'zatca_production_secret',
        'zatca_last_invoice_hash', 'zatca_linked_at', 'zatca_last_sync_at', 'zatca_icv_counter',
        'project_prefix', 'next_project_number',
        'employee_prefix', 'next_employee_number', 'payroll_run_prefix', 'next_payroll_run_number',
        'pos_sale_prefix', 'next_pos_sale_number',
        'restaurant_order_prefix', 'next_restaurant_order_number',
        'repair_job_prefix', 'next_repair_job_number',
        'machinery_prefix', 'next_machinery_number',
        'rental_contract_prefix', 'next_rental_contract_number',
        'letter_prefix', 'next_letter_number',
        'delivery_note_prefix', 'next_delivery_note_number',
    ];

    // Mirrors the migration's DB-level defaults on the in-memory model:
    // Eloquent doesn't reflect column defaults on a freshly created()
    // instance unless it's refreshed, so nextInvoiceNumber() etc. would
    // otherwise operate on null attributes right after Company::create().
    protected $attributes = [
        'invoice_prefix' => 'INV',
        'next_invoice_number' => 1,
        'credit_note_prefix' => 'CN',
        'next_credit_note_number' => 1,
        'debit_note_prefix' => 'DN',
        'next_debit_note_number' => 1,
        'purchase_return_prefix' => 'PR',
        'next_purchase_return_number' => 1,
        'subcontractor_deduction_prefix' => 'SD',
        'next_subcontractor_deduction_number' => 1,
        'quotation_prefix' => 'QTN',
        'next_quotation_number' => 1,
        'proforma_prefix' => 'PRO',
        'next_proforma_number' => 1,
        'receipt_prefix' => 'RV',
        'next_receipt_number' => 1,
        'payment_voucher_prefix' => 'PV',
        'next_payment_voucher_number' => 1,
        'bill_prefix' => 'BILL',
        'next_bill_number' => 1,
        'po_prefix' => 'PO',
        'next_po_number' => 1,
        'pr_prefix' => 'PRQ',
        'next_pr_number' => 1,
        'change_order_prefix' => 'CO',
        'next_change_order_number' => 1,
        'wo_prefix' => 'WO',
        'next_wo_number' => 1,
        'journal_prefix' => 'JE',
        'next_journal_number' => 1,
        'project_prefix' => 'PROJ',
        'next_project_number' => 1,
        'employee_prefix' => 'EMP',
        'next_employee_number' => 1,
        'payroll_run_prefix' => 'PR-RUN',
        'next_payroll_run_number' => 1,
        'pos_sale_prefix' => 'POS',
        'next_pos_sale_number' => 1,
        'restaurant_order_prefix' => 'ORD',
        'next_restaurant_order_number' => 1,
        'repair_job_prefix' => 'JOB',
        'next_repair_job_number' => 1,
        'machinery_prefix' => 'EQ',
        'next_machinery_number' => 1,
        'rental_contract_prefix' => 'RC',
        'next_rental_contract_number' => 1,
        'hire_in_contract_prefix' => 'HC',
        'next_hire_in_contract_number' => 1,
        'letter_prefix' => 'LTR',
        'next_letter_number' => 1,
        'delivery_note_prefix' => 'DO',
        'next_delivery_note_number' => 1,
        'primary_customer_type' => 'mixed',
        'negative_number_format' => 'minus',
        'currency' => 'SAR',
        'locale' => 'en',
        'status' => 'active',
        'zatca_environment' => 'developer',
        'zatca_sync_frequency' => 'manual',
        'zatca_sync_b2b' => true,
        'zatca_sync_b2c' => true,
        'zatca_onboarding_status' => 'not_started',
        'invoice_dunning_enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'trial_ends_at' => 'datetime',
            'two_factor_enforce_from' => 'datetime',
            'is_demo' => 'boolean',
            'pos_auto_print_receipt' => 'boolean',
            'sku_auto_generate' => 'boolean',
            'sku_next_number' => 'integer',
            'barcode_length' => 'integer',
            'vat_makes_exempt_supplies' => 'boolean',
            'vat_recovery_percentage' => 'decimal:2',
            'zatca_sync_b2b' => 'boolean',
            'zatca_sync_b2c' => 'boolean',
            'zatca_private_key' => 'encrypted',
            'zatca_compliance_csid' => 'encrypted',
            'zatca_compliance_secret' => 'encrypted',
            'zatca_production_csid' => 'encrypted',
            'zatca_production_secret' => 'encrypted',
            'zatca_linked_at' => 'datetime',
            'zatca_last_sync_at' => 'datetime',
            'po_approval_threshold' => 'decimal:2',
            'expense_approval_threshold' => 'decimal:2',
            'invoice_approval_threshold' => 'decimal:2',
            'quotation_approval_threshold' => 'decimal:2',
            'manual_journal_approval_threshold' => 'decimal:2',
            'payment_voucher_approval_threshold' => 'decimal:2',
            'receipt_voucher_approval_threshold' => 'decimal:2',
            'bill_approval_threshold' => 'decimal:2',
            'document_numbering_resets_yearly' => 'boolean',
            'invoice_dunning_enabled' => 'boolean',
            'cost_center_required_on_sales' => 'boolean',
            'cost_center_required_on_expenses' => 'boolean',
            'financial_statements_auto_email_enabled' => 'boolean',
            'default_payment_terms_days' => 'integer',
            'price_lists_enabled' => 'boolean',
            'customer_po_enabled' => 'boolean',
            'item_expense_accounts_enabled' => 'boolean',
            'delivery_from_orders_enabled' => 'boolean',
            'max_discount_enabled' => 'boolean',
            'max_discount_percent' => 'decimal:2',
            'early_payment_discount_enabled' => 'boolean',
            'show_payment_terms' => 'boolean',
            'goods_receipts_enabled' => 'boolean',
            'line_discounts_enabled' => 'boolean',
            'rounding_tolerance' => 'decimal:2',
            'overtime_multiplier' => 'decimal:2',
            'late_fee_enabled' => 'boolean',
            'due_reminder_enabled' => 'boolean',
            'client_default_discount_enabled' => 'boolean',
            'quotation_expiry_reminder_enabled' => 'boolean',
            'quotation_expiry_reminder_email_client' => 'boolean',
            'duplicate_bill_guard' => 'boolean',
            'new_device_alert' => 'boolean',
            'warn_below_cost' => 'boolean',
            'inventory_ppv_enabled' => 'boolean',
            'restrict_cost_visibility' => 'boolean',
            'require_void_reason' => 'boolean',
            'mark_reprints_as_copy' => 'boolean',
            'password_require_complexity' => 'boolean',
            'branch_document_numbering' => 'boolean',
            'payment_receipt_email' => 'boolean',
            'auto_exchange_rates' => 'boolean',
            'auto_statements_enabled' => 'boolean',
            'supplier_portal_enabled' => 'boolean',
            'nitaqat_thresholds' => 'array',
            'late_fee_value' => 'decimal:2',
            'accounting_lock_date' => 'date',
            'staff_lock_date' => 'date',
            'last_anomaly_alert_sent_at' => 'date',
            'books_start_date' => 'date',
            'employee_doc_reminder_sent_at' => 'datetime',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Who billing-related emails (welcome, receipts, renewal reminders) go
     * to — there can be more than one owner, and staff accounts shouldn't
     * see the company's payment details.
     */
    public function owners(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'owner');
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function expenseCategories(): HasMany
    {
        return $this->hasMany(ExpenseCategory::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    private bool $activeSubscriptionResolved = false;

    private ?Subscription $cachedActiveSubscription = null;

    /**
     * "system is working very slow now... on going any page" —
     * hasFeature()/hasModule() (route middleware on most protected
     * routes, plus assorted inline checks) both go through this, so an
     * unmemoized query here ran at least once, often several times,
     * on every single request. Memoized per Company instance only — no
     * cross-request cache — since Auth::user()->company already resolves
     * to the same cached instance for the lifetime of one request, this
     * alone collapses N identical queries down to 1 without risking
     * seeing a subscription change made by a *different* request. A
     * same-request mutation (every lifecycle method here calls ->update()
     * on this exact object, never replaces it) is still reflected
     * correctly, since the cached reference and the mutated one are the
     * same PHP object.
     */
    public function activeSubscription(): ?Subscription
    {
        if (! $this->activeSubscriptionResolved) {
            $this->cachedActiveSubscription = $this->subscriptions()
                ->whereIn('status', Subscription::NON_TERMINAL_STATUSES)
                ->with('plan')
                ->latest('id')
                ->first();
            $this->activeSubscriptionResolved = true;
        }

        return $this->cachedActiveSubscription;
    }

    /**
     * Real (not estimated) storage usage: the sum of every attachment's
     * byte size, queried without the tenant scope since this is called
     * from platform-admin context where auth()->user() has no company_id.
     */
    public function storageUsedBytes(): int
    {
        return (int) Attachment::withoutGlobalScopes()->where('company_id', $this->id)->sum('size');
    }

    /**
     * Whether this company has ever had a Subscription row at all — used
     * to tell "never subscribed" (a data/test setup gap, harmless to leave
     * unblocked — see hasFeature()/hasReachedPlanLimit() below) apart from
     * "had one and it lapsed to a terminal state" (cancelled/expired),
     * which must never be treated the same as unlimited access.
     */
    protected function hasEverHadASubscription(): bool
    {
        return $this->subscriptions()->exists();
    }

    /**
     * Whether creating one more of $type would exceed the company's active
     * plan limit. A plan with no limit set for $type (null = unlimited) is
     * never blocked. A company that has never had a subscription at all is
     * never blocked either (unchanged legacy behavior — real signups
     * always get one atomically, so this only matters for
     * seeded/test/admin-created companies). A company whose subscription
     * exists but has lapsed to a terminal state (cancelled/expired) IS
     * blocked from creating new records — security audit finding CRIT-03:
     * this used to return false (never blocked) for that case too, meaning
     * a company that stopped paying ended up with *more* access than one
     * still being actively chased for payment.
     *
     * The six keys also registered in App\Support\LimitRegistry (Module 07)
     * delegate to UsageLimitService, so they automatically become
     * override-aware (a Super Admin can raise or unlimit a single company's
     * cap) without any change to this method's 8 existing call sites.
     * invoice_templates/bank_accounts aren't part of that registry and keep
     * their original inline logic exactly as before.
     */
    public function hasReachedPlanLimit(string $type): bool
    {
        if (LimitRegistry::isValid($type)) {
            return app(UsageLimitService::class)->reached($this, $type);
        }

        $subscription = $this->activeSubscription();

        if (! $subscription) {
            return $this->hasEverHadASubscription();
        }

        $plan = $subscription->plan;

        [$limit, $used] = match ($type) {
            'invoice_templates' => [$plan->max_invoice_templates, $this->invoiceTemplates()->count()],
            'bank_accounts' => [$plan->max_bank_accounts, $this->bankAccounts()->count()],
            default => [null, 0],
        };

        return $limit !== null && $used >= $limit;
    }

    /**
     * Whether the company's active plan includes a given feature (see
     * Plan::FEATURE_KEYS). A company that has never had a subscription at
     * all is never blocked here (unchanged legacy behavior, see
     * hasReachedPlanLimit()'s docblock). A company whose subscription
     * exists but has lapsed to a terminal state (cancelled/expired) loses
     * every plan feature — security audit finding CRIT-03: previously it
     * kept every feature unlocked, indefinitely, for free.
     */
    public function hasFeature(string $key): bool
    {
        $subscription = $this->activeSubscription();

        if (! $subscription) {
            return ! $this->hasEverHadASubscription();
        }

        return $subscription->plan->hasFeature($key);
    }

    /**
     * Commercial audit finding A8: every next*Number() method used to read
     * its counter column from the already-loaded PHP model, then call
     * increment() (an atomic `col = col + 1` in SQL, but issued after the
     * read that produced the *displayed* number). Two requests that both
     * loaded the company before either committed could read the same
     * counter value and hand out the same document number — the DB-side
     * increments would still both apply, just one higher than the other,
     * leaving a gap and a duplicate instead of a clean sequence.
     *
     * lockForUpdate() re-reads the counter fresh and blocks any other
     * transaction trying to do the same until this one commits, so
     * concurrent saves are serialized on this row instead of racing.
     * Every caller already wraps its next*Number() call in its own
     * DB::transaction() (invoice/bill/etc. creation), so this join the
     * same transaction rather than opening a separate one.
     */
    /**
     * QA audit finding: a single column was being reused as BOTH the
     * lifetime counter and the yearly counter — turning yearly numbering
     * on reset it to 1 the moment the stored fiscal year didn't match
     * today's (discarding whatever lifetime count it already held), and
     * turning it back off then read that corrupted, rewound value and
     * handed out a number that collided with one already on a real
     * document (INV-00001, INV-00002, toggle yearly on and back off,
     * get INV-00002 again).
     *
     * $column itself now NEVER rewinds in either mode — it's a single,
     * strictly-increasing counter regardless of how many times the
     * company flips document_numbering_resets_yearly on and off.
     * $fiscalYearBaselineColumn records where that counter stood the
     * moment each new fiscal year was first encountered; the number
     * actually shown to the user in yearly mode is just
     * ($column's new value - that baseline), so it still counts 1, 2, 3…
     * within each year, but the shared storage underneath it can no
     * longer ever go backward and collide with something already
     * allocated.
     */
    private function nextSequenceNumber(string $column, ?string $fiscalYearColumn = null, ?string $fiscalYearBaselineColumn = null): int
    {
        return DB::transaction(function () use ($column, $fiscalYearColumn, $fiscalYearBaselineColumn) {
            if ($fiscalYearColumn === null) {
                $current = (int) self::query()->whereKey($this->id)->lockForUpdate()->value($column);

                self::query()->whereKey($this->id)->update([$column => $current + 1]);
                $this->{$column} = $current + 1;

                return $current;
            }

            // Audit finding NUM-05: the yearly-relative number resets to 1
            // the moment the fiscal year it last represented no longer
            // matches today's — computed and compared inside this same
            // locked transaction as the increment itself, so two
            // concurrent requests spanning the rollover can't both reset
            // and both hand out "00001". Only $fiscalYearBaselineColumn
            // moves when that happens now — $column keeps climbing.
            $row = self::query()->whereKey($this->id)->lockForUpdate()->first([$column, $fiscalYearColumn, $fiscalYearBaselineColumn]);
            $current = (int) $row->{$column};
            $currentFiscalYear = $this->currentFiscalYearLabel();
            $baseline = (int) $row->{$fiscalYearBaselineColumn};
            $storedFiscalYear = (string) $row->{$fiscalYearColumn};

            if ($storedFiscalYear !== $currentFiscalYear) {
                $baseline = $current;
            } elseif ($baseline === 0) {
                // QA follow-up finding: a company that was ALREADY in
                // yearly mode before the *_baseline column existed had
                // $column storing the in-year count directly (1-indexed),
                // not a lifetime count. The baseline migration defaults
                // every company to 0, and because $storedFiscalYear
                // already matches here, the mismatch branch above never
                // fires to correct it — silently shifting every number
                // this company hands out by one for the rest of the year.
                // next_invoice_number (and its siblings) never legitimately
                // sits below 1, so baseline can only genuinely be 0 here
                // because it was never initialized: treat that the same
                // as "this column already IS the in-year count", i.e. a
                // baseline of 1 — current - 1 + 1 reproduces $current
                // unchanged instead of advancing past it.
                $baseline = 1;
            }

            self::query()->whereKey($this->id)->update([
                $column => $current + 1,
                $fiscalYearColumn => $currentFiscalYear,
                $fiscalYearBaselineColumn => $baseline,
            ]);
            $this->{$column} = $current + 1;
            $this->{$fiscalYearColumn} = $currentFiscalYear;
            $this->{$fiscalYearBaselineColumn} = $baseline;

            // +1 so the first document of a fiscal year is numbered 1,
            // not 0 (baseline === current the moment a year starts).
            return $current - $baseline + 1;
        });
    }

    /**
     * Same fiscal-year boundary ResolvesReportPeriod::fiscalYearBounds()
     * uses for reports, evaluated against "now" — a document number is
     * allocated at creation time, not backdated to a document's own
     * (possibly different) issue_date.
     */
    /**
     * Same running-counter mechanism as invoice/bill/etc. numbering
     * (lockForUpdate-protected against two items auto-generating the
     * same SKU concurrently) — see ItemController::store() and
     * ItemSettingsController for where sku_prefix/sku_auto_generate are
     * configured.
     */
    public function nextSkuNumber(): int
    {
        return $this->nextSequenceNumber('sku_next_number');
    }

    public function currentFiscalYearLabel(): string
    {
        $startMonth = (int) ($this->fiscal_year_start ?: Setting::get('general_fiscal_year_start', 1));
        $startMonth = $startMonth >= 1 && $startMonth <= 12 ? $startMonth : 1;

        $now = now();
        $start = $now->copy()->startOfMonth()->month($startMonth);
        if ($now->month < $startMonth) {
            $start->subYear();
        }

        return (string) $start->year;
    }

    /**
     * The start of the fiscal year that contains $date — same
     * fiscal_year_start logic as currentFiscalYearLabel(), just not
     * pinned to "now". Used by the Financial Year Close preview to
     * show net income for the stretch actually being closed, not an
     * arbitrary calendar year.
     */
    public function fiscalYearStartFor(Carbon $date): Carbon
    {
        $startMonth = (int) ($this->fiscal_year_start ?: Setting::get('general_fiscal_year_start', 1));
        $startMonth = $startMonth >= 1 && $startMonth <= 12 ? $startMonth : 1;

        $start = $date->copy()->startOfMonth()->month($startMonth);
        if ($date->month < $startMonth) {
            $start->subYear();
        }

        return $start->startOfDay();
    }

    /**
     * Shared formatting for every document type's next*Number(): off by
     * default (document_numbering_resets_yearly = false), identical to
     * today's plain lifetime counter for every company until an owner
     * opts in via Settings. Once on, the formatted number embeds the
     * current fiscal year and the underlying counter restarts at 1 each
     * time the fiscal year rolls over.
     */
    /**
     * $isTaken, when given, is consulted after every candidate number is
     * formatted; while it returns true, the underlying counter is
     * advanced again and a new candidate is formatted. QA follow-up
     * finding: pre-fix software could rewind next_*_number below a
     * number already issued on a real document (see the
     * 2026_11_19_010000 migration's docblock) — that migration
     * reconciles every company's counter against its actual historical
     * records once, but this loop is the defense that holds regardless
     * of whether that reconciliation has run, e.g. for a database
     * restored from an older backup. It never fires in ordinary
     * operation: the counter this function itself hands out can never
     * collide with itself.
     */
    private function formatYearScopedNumber(string $prefix, string $numberColumn, string $fiscalYearColumn, int $pad = 5, ?\Closure $isTaken = null): string
    {
        do {
            if (! $this->document_numbering_resets_yearly) {
                $number = $this->nextSequenceNumber($numberColumn);
                $formatted = $prefix.'-'.str_pad((string) $number, $pad, '0', STR_PAD_LEFT);
            } else {
                $fiscalYear = $this->currentFiscalYearLabel();
                $number = $this->nextSequenceNumber($numberColumn, $fiscalYearColumn, $fiscalYearColumn.'_baseline');
                $formatted = $prefix.'-'.$fiscalYear.'-'.str_pad((string) $number, $pad, '0', STR_PAD_LEFT);
            }
        } while ($isTaken !== null && $isTaken($formatted));

        return $formatted;
    }

    public function nextInvoiceNumber(?int $branchId = null): string
    {
        // Opt-in: a branch with its own prefix draws from its own series
        // (INV-RUH-00001). Every other case keeps the company-wide sequence.
        if ($this->branch_document_numbering) {
            $branch = Branch::withoutGlobalScopes()->where('company_id', $this->id)->find($branchId ?? $this->default_branch_id);
            if ($branch && $branch->invoice_prefix) {
                return $branch->nextInvoiceNumber($this);
            }
        }

        return $this->formatYearScopedNumber($this->invoice_prefix, 'next_invoice_number', 'invoice_number_fiscal_year', 5, fn (string $number) => Invoice::withTrashed()->where('company_id', $this->id)->where('invoice_number', $number)->exists());
    }

    /**
     * A separate numbering series from nextInvoiceNumber(), used only by
     * PlatformInvoiceService for real ZATCA tax invoices it generates on
     * subscription payments — so an operator who also runs their own
     * real business through this same company account (e.g. their own
     * construction/services invoices) never sees the two interleaved or
     * skipping numbers because of each other.
     */
    public function nextPlatformInvoiceNumber(): string
    {
        $number = $this->nextSequenceNumber('next_platform_invoice_number');
        $prefix = Setting::get('platform_billing_invoice_prefix') ?: 'SUB';

        return $prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextCreditNoteNumber(): string
    {
        return $this->formatYearScopedNumber($this->credit_note_prefix, 'next_credit_note_number', 'credit_note_number_fiscal_year', 5, fn (string $number) => CreditNote::where('company_id', $this->id)->where('credit_note_number', $number)->exists());
    }

    public function nextDebitNoteNumber(): string
    {
        return $this->formatYearScopedNumber($this->debit_note_prefix, 'next_debit_note_number', 'debit_note_number_fiscal_year', 5, fn (string $number) => DebitNote::where('company_id', $this->id)->where('debit_note_number', $number)->exists());
    }

    public function nextPrepaymentNumber(): string
    {
        return $this->formatYearScopedNumber($this->prepayment_prefix, 'next_prepayment_number', 'prepayment_number_fiscal_year', 5, fn (string $number) => PrepaymentInvoice::where('company_id', $this->id)->where('prepayment_number', $number)->exists());
    }

    public function nextPurchaseReturnNumber(): string
    {
        $number = $this->nextSequenceNumber('next_purchase_return_number');

        return $this->purchase_return_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextSubcontractorDeductionNumber(): string
    {
        $number = $this->nextSequenceNumber('next_subcontractor_deduction_number');

        return $this->subcontractor_deduction_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextEmployeeNumber(): string
    {
        $number = $this->nextSequenceNumber('next_employee_number');

        return $this->employee_prefix.'-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    public function nextPayrollRunNumber(): string
    {
        $number = $this->nextSequenceNumber('next_payroll_run_number');

        return $this->payroll_run_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextPosSaleNumber(): string
    {
        $number = $this->nextSequenceNumber('next_pos_sale_number');

        return $this->pos_sale_prefix.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public function nextRestaurantOrderNumber(): string
    {
        $number = $this->nextSequenceNumber('next_restaurant_order_number');

        return $this->restaurant_order_prefix.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public function nextRepairJobNumber(): string
    {
        $number = $this->nextSequenceNumber('next_repair_job_number');

        return $this->repair_job_prefix.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public function nextMachineryNumber(): string
    {
        $number = $this->nextSequenceNumber('next_machinery_number');

        return $this->machinery_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextRentalContractNumber(): string
    {
        $number = $this->nextSequenceNumber('next_rental_contract_number');

        return $this->rental_contract_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextHireInContractNumber(): string
    {
        $number = $this->nextSequenceNumber('next_hire_in_contract_number');

        return $this->hire_in_contract_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    /**
     * The reference number is only a starting suggestion — CompanyLetter
     * lets it be retyped per letter (e.g. to match an external format like
     * "DCC/QTN-00003/HO-01"), since no bespoke multi-segment numbering
     * scheme exists anywhere else in the app to build one for here either.
     */
    public function nextLetterNumber(): string
    {
        $number = $this->nextSequenceNumber('next_letter_number');

        return $this->letter_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextDeliveryNoteNumber(): string
    {
        $number = $this->nextSequenceNumber('next_delivery_note_number');

        return $this->delivery_note_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function deliveryNotes(): HasMany
    {
        return $this->hasMany(DeliveryNote::class);
    }

    public function nextQuotationNumber(string $type = 'quotation'): string
    {
        $isTaken = fn (string $number) => Quotation::withTrashed()->where('company_id', $this->id)->where('type', $type)->where('quotation_number', $number)->exists();

        if ($type === 'proforma') {
            return $this->formatYearScopedNumber($this->proforma_prefix, 'next_proforma_number', 'proforma_number_fiscal_year', 5, $isTaken);
        }

        return $this->formatYearScopedNumber($this->quotation_prefix, 'next_quotation_number', 'quotation_number_fiscal_year', 5, $isTaken);
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(BankAccount::class);
    }

    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    public function defaultBankAccount(): ?BankAccount
    {
        return $this->default_bank_account_id ? BankAccount::find($this->default_bank_account_id) : null;
    }

    /**
     * Invoices require a client_id, but a POS sale may have none (a
     * walk-in/anonymous buyer) — standard practice for a B2C simplified
     * tax invoice under ZATCA, which doesn't require buyer identification
     * the way a standard invoice does. Lazily finds-or-creates one
     * generic client per company to stand in for these.
     */
    public function walkInClient(): Client
    {
        return $this->clients()->firstOrCreate(
            ['client_code' => 'WALK-IN'],
            ['type' => 'individual', 'name' => 'Walk-in Customer', 'name_ar' => 'عميل نقدي', 'is_vat_registered' => false]
        );
    }

    public function poRequiresApproval(float $total): bool
    {
        return $this->po_approval_threshold !== null && $total >= (float) $this->po_approval_threshold;
    }

    public function expenseRequiresApproval(float $amount): bool
    {
        return $this->expense_approval_threshold !== null && $amount >= (float) $this->expense_approval_threshold;
    }

    public function invoiceRequiresApproval(float $total): bool
    {
        return $this->invoice_approval_threshold !== null && $total >= (float) $this->invoice_approval_threshold;
    }

    public function quotationRequiresApproval(float $total): bool
    {
        return $this->quotation_approval_threshold !== null && $total >= (float) $this->quotation_approval_threshold;
    }

    /** Audit finding GL-6 — mirrors the PO/expense/invoice/quotation threshold pattern for direct manual journal postings. */
    public function manualJournalRequiresApproval(float $total): bool
    {
        return $this->manual_journal_approval_threshold !== null && $total >= (float) $this->manual_journal_approval_threshold;
    }

    /** Audit finding CASH-06 — same pattern, for direct outgoing cash. */
    public function paymentVoucherRequiresApproval(float $amount): bool
    {
        return $this->payment_voucher_approval_threshold !== null && $amount >= (float) $this->payment_voucher_approval_threshold;
    }

    public function receiptVoucherRequiresApproval(float $amount): bool
    {
        return $this->receipt_voucher_approval_threshold !== null && $amount >= (float) $this->receipt_voucher_approval_threshold;
    }

    public function billRequiresApproval(float $total): bool
    {
        return $this->bill_approval_threshold !== null && $total >= (float) $this->bill_approval_threshold;
    }

    /**
     * Which cost centre types (department/project/branch) this company
     * actually uses — a comma-separated subset of CostCenterController::
     * TYPES, or every type when left unset (every company's behavior
     * before this setting existed, and the default for a new one).
     *
     * @return array<int, string>
     */
    public function costCenterScopeTypes(): array
    {
        if (! $this->cost_center_scope) {
            return ['department', 'project', 'branch'];
        }

        return array_values(array_filter(explode(',', $this->cost_center_scope)));
    }

    public function formatNumber(float $amount, int $decimals = 2): string
    {
        $formatted = number_format(abs($amount), $decimals);

        if ($amount >= 0) {
            return $formatted;
        }

        return $this->negative_number_format === 'parentheses' ? "($formatted)" : "-$formatted";
    }

    public function nextReceiptNumber(): string
    {
        $number = $this->nextSequenceNumber('next_receipt_number');

        return $this->receipt_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextPaymentVoucherNumber(): string
    {
        $number = $this->nextSequenceNumber('next_payment_voucher_number');

        return $this->payment_voucher_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextBillNumber(): string
    {
        $number = $this->nextSequenceNumber('next_bill_number');

        return $this->bill_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextPoNumber(): string
    {
        $number = $this->nextSequenceNumber('next_po_number');

        return $this->po_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextPrNumber(): string
    {
        $number = $this->nextSequenceNumber('next_pr_number');

        return $this->pr_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextChangeOrderNumber(): string
    {
        $number = $this->nextSequenceNumber('next_change_order_number');

        return $this->change_order_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextWoNumber(): string
    {
        $number = $this->nextSequenceNumber('next_wo_number');

        return $this->wo_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextJournalNumber(): string
    {
        $number = $this->nextSequenceNumber('next_journal_number');

        return $this->journal_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Fixed asset codes used to be a random 6-digit suffix (collision-
     * checked, never meant to carry any order) — see
     * FixedAsset::generateAssetCode()'s own history. A sequential counter
     * here instead means a newly registered asset's code naturally
     * continues on from wherever Admin\DocumentRenumberingService last
     * left this company's assets after a date-ordered renumber, rather
     * than immediately reintroducing a random code into an otherwise
     * ordered sequence.
     */
    public function nextAssetNumber(): string
    {
        $number = $this->nextSequenceNumber('next_asset_number');

        return $this->asset_prefix.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public function nextExpenseNumber(): string
    {
        $number = $this->nextSequenceNumber('next_expense_number');

        return $this->expense_prefix.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    public function nextProjectCode(): string
    {
        $number = $this->nextSequenceNumber('next_project_number');

        return $this->project_prefix.'_'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function payrollRuns(): HasMany
    {
        return $this->hasMany(PayrollRun::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function defaultBranch(): ?Branch
    {
        return $this->default_branch_id ? Branch::find($this->default_branch_id) : null;
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    /**
     * Single source of truth for "is this company currently allowed to
     * use the product at all" — checked identically by web requests
     * (EnsureCompanyActive), API requests (EnsureApiCompanyActive), and
     * every background command that creates financial records
     * (invoices:generate-recurring, expenses:generate-recurring,
     * journals:generate-recurring, assets:run-depreciation,
     * zatca:sync-invoices).
     *
     * False when: a Super Admin has manually suspended the company
     * (status column, Module 03); the automatic non-payment dunning
     * ladder has suspended its subscription
     * (SubscriptionLifecycleService — reaching 'suspended' is the rung
     * that actually cuts access, not 'past_due'/'grace_period', which
     * are deliberately still-working grace stages); or its subscription
     * has lapsed all the way to a terminal state (cancelled/expired).
     * True for a company mid-grace-period, or one that has never had a
     * subscription at all (unchanged legacy behavior — see
     * hasFeature()'s docblock for why that case is left alone).
     *
     * Security audit finding D-0: before this method existed, none of
     * the three enforcement points agreed on what "suspended" meant —
     * the web blocked only the manual Company::status column, the API
     * checked nothing at all, and background jobs kept creating real
     * invoices/journal entries/ZATCA submissions for a company an admin
     * had already suspended.
     */
    public function isOperational(): bool
    {
        if ($this->isSuspended()) {
            return false;
        }

        $latestSubscription = $this->subscriptions()->latest('id')->first();

        if (! $latestSubscription) {
            return true;
        }

        return ! in_array($latestSubscription->status, ['suspended', 'cancelled', 'expired'], true);
    }

    /**
     * True for the shared sandbox/demo company (Module 23) — never true
     * for a real customer's account. Checked by
     * App\Http\Middleware\PreventDemoDestruction and the payment/ZATCA
     * guards in BillingController/ZatcaSyncService/ZatcaController to
     * keep the demo account safe regardless of its own status/settings.
     */
    public function isDemo(): bool
    {
        return (bool) $this->is_demo;
    }

    public function zatcaInvoiceLogs(): HasMany
    {
        return $this->hasMany(ZatcaInvoiceLog::class);
    }

    /**
     * Whether this company has EVER touched ZATCA in any way — onboarding
     * begun, a certificate issued, or a single invoice/credit-note/debit-
     * note log row (even a 'simulation' environment one). Deliberately
     * broader and more conservative than isZatcaOnboarded() (which only
     * cares about live production clearance): this gates destructive
     * ledger-correction tooling (see LedgerIntegrityService), where the
     * question isn't "are we live with ZATCA" but "could this company's
     * historical records already be referenced by anything ZATCA has
     * ever seen" — a compliance-environment test submission still counts.
     */
    public function hasAnyZatcaActivity(): bool
    {
        return $this->zatca_onboarding_status !== 'not_started'
            || (bool) $this->zatca_production_csid
            || (bool) $this->zatca_compliance_csid
            || $this->zatcaInvoiceLogs()->exists()
            || ZatcaCreditNoteLog::where('company_id', $this->id)->exists()
            || ZatcaDebitNoteLog::where('company_id', $this->id)->exists();
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function invoiceTemplates(): HasMany
    {
        return $this->hasMany(InvoiceTemplate::class);
    }

    public function cashTrackers(): HasMany
    {
        return $this->hasMany(CashTracker::class);
    }

    public function restaurantTables(): HasMany
    {
        return $this->hasMany(RestaurantTable::class);
    }

    public function restaurantOrders(): HasMany
    {
        return $this->hasMany(RestaurantOrder::class);
    }

    public function moduleRequests(): HasMany
    {
        return $this->hasMany(ModuleRequest::class);
    }

    public function repairJobs(): HasMany
    {
        return $this->hasMany(RepairJob::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function zakatCalculations(): HasMany
    {
        return $this->hasMany(ZakatCalculation::class);
    }

    public function incomeTaxCalculations(): HasMany
    {
        return $this->hasMany(IncomeTaxCalculation::class);
    }

    public function vatReturnPeriods(): HasMany
    {
        return $this->hasMany(VatReturnPeriod::class);
    }

    public function fxRevaluations(): HasMany
    {
        return $this->hasMany(FxRevaluation::class);
    }

    public function fixedAssets(): HasMany
    {
        return $this->hasMany(FixedAsset::class);
    }

    public function accountMappings(): HasMany
    {
        return $this->hasMany(AccountMapping::class);
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function costCenters(): HasMany
    {
        return $this->hasMany(CostCenter::class);
    }

    public function costCenterLinks(): HasMany
    {
        return $this->hasMany(CostCenterLink::class);
    }

    /**
     * The template that should style a given document type: the closest
     * default (type-specific default, else the "all types" default), or
     * null if the company hasn't set one up — callers fall back to the
     * hardcoded look.
     */
    /**
     * Like defaultTemplateFor(), but a client can have its own template for
     * sales documents (some customers, such as government bodies, ask for a
     * specific layout). Falls back to the company default when the client
     * has none, or when the chosen template no longer fits the document type.
     */
    public function templateFor(string $documentType, ?Client $client): ?InvoiceTemplate
    {
        $isQuotation = in_array($documentType, ['quotation', 'proforma'], true);
        $id = $client ? ($isQuotation ? $client->quotation_template_id : $client->invoice_template_id) : null;

        if ($id) {
            $types = $isQuotation ? ['quotation', 'proforma', 'all'] : [$documentType, 'all'];
            $template = $this->invoiceTemplates()->whereKey($id)->whereIn('document_type', $types)->first();

            if ($template) {
                return $template;
            }
        }

        return $this->defaultTemplateFor($documentType);
    }

    public function defaultTemplateFor(string $documentType): ?InvoiceTemplate
    {
        $candidates = $this->invoiceTemplates()
            ->where('is_default', true)
            ->whereIn('document_type', [$documentType, 'all'])
            ->get();

        return $candidates->firstWhere('document_type', $documentType) ?? $candidates->firstWhere('document_type', 'all');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->whereNotNull('document_type')->latest('id');
    }

    /**
     * True only once ZATCA has actually issued a production CSID — not
     * just when the status flag says 'onboarded'. Onboarding used to
     * (incorrectly) set that flag straight after the compliance CSID
     * step for non-production environments, before any production
     * credential existed; checking the credential itself here means any
     * company still carrying that stale status self-heals back to "not
     * onboarded" instead of silently claiming a connection that was
     * never established.
     */
    public function isZatcaOnboarded(): bool
    {
        return $this->zatca_onboarding_status === 'onboarded'
            && (bool) $this->zatca_production_csid
            && $this->hasFeature('zatca_phase2')
            && $this->zatcaIntegrationMode() === self::ZATCA_MODE_PHASE2;
    }

    /**
     * Falls back to 'phase1' (not 'disabled') for a null/empty column —
     * the historical, always-on-QR behavior every company had before this
     * switch existed, so a row that predates the backfill (or a test
     * factory that doesn't set it) never silently loses its QR code.
     */
    public function zatcaIntegrationMode(): string
    {
        return in_array($this->zatca_integration_mode, self::ZATCA_MODES, true)
            ? $this->zatca_integration_mode
            : self::ZATCA_MODE_PHASE1;
    }

    public function isZatcaQrEnabled(): bool
    {
        return $this->zatcaIntegrationMode() !== self::ZATCA_MODE_DISABLED;
    }

    /**
     * The credential actual clearance/reporting submissions must
     * authenticate with. Despite the name, ZATCA requires this
     * production-CSID exchange in every environment (developer,
     * simulation, and production alike) — the compliance CSID from
     * onboarding step 2 is only valid for the compliance-check call
     * itself and is rejected (401) if used for clearance/reporting.
     */
    public function zatcaCsidFor(): ?string
    {
        return $this->zatca_production_csid;
    }

    public function zatcaSecretFor(): ?string
    {
        return $this->zatca_production_secret;
    }

    /**
     * The zatca_* columns on this row are always "whichever environment
     * is currently selected" — every other read site (admin filtering/
     * stats, the scheduled sync command, this company's own ZATCA
     * dashboard) depends on that and is untouched by this method. What
     * used to happen on an environment switch (ZatcaController::
     * updateSettings()) was a hard reset of those columns to blank,
     * which silently discarded a *different* environment's already
     * -completed onboarding the moment you switched back to it — a
     * company that finished Simulation, then finished Production, then
     * switched back to Simulation would be asked to redo CSR/OTP/
     * compliance from scratch, even though nothing about Simulation
     * itself had changed.
     *
     * Fixed by treating each environment's zatca_environment_credentials
     * row as a save slot: the current columns are stashed into the slot
     * for the environment being left, then the slot for the environment
     * being entered (or a blank default, the first time it's visited) is
     * loaded back onto the columns. No caller elsewhere needs to change.
     */
    public function switchZatcaEnvironment(string $newEnvironment): void
    {
        // Same guard as ZatcaApiClient::baseUrl() and for the same
        // reason: the only current caller already validates this against
        // 'in:developer,simulation,production', so this should never
        // actually throw — it exists so a future caller that bypasses
        // that validation fails loudly instead of silently landing this
        // company on a bogus environment value that baseUrl() would then
        // (now also loudly) refuse to resolve.
        if (! in_array($newEnvironment, ['developer', 'simulation', 'production'], true)) {
            throw new \InvalidArgumentException("Unknown ZATCA environment: {$newEnvironment}");
        }

        if ($newEnvironment === $this->zatca_environment) {
            return;
        }

        $fields = [
            'onboarding_status' => 'zatca_onboarding_status', 'egs_serial' => 'zatca_egs_serial',
            'common_name' => 'zatca_common_name', 'organization_unit_name' => 'zatca_organization_unit_name',
            'business_category' => 'zatca_business_category', 'csr' => 'zatca_csr', 'private_key' => 'zatca_private_key',
            'compliance_request_id' => 'zatca_compliance_request_id', 'compliance_csid' => 'zatca_compliance_csid',
            'compliance_secret' => 'zatca_compliance_secret', 'production_request_id' => 'zatca_production_request_id',
            'production_csid' => 'zatca_production_csid', 'production_secret' => 'zatca_production_secret',
            'last_invoice_hash' => 'zatca_last_invoice_hash', 'linked_at' => 'zatca_linked_at', 'last_sync_at' => 'zatca_last_sync_at',
            // The mandatory Invoice Counter Value is scoped per
            // environment exactly like the hash chain above — stashed
            // and restored the same way, so switching environments can
            // never hand the one being entered a counter left over from
            // the one being left.
            'icv_counter' => 'zatca_icv_counter',
        ];

        ZatcaEnvironmentCredential::updateOrCreate(
            ['company_id' => $this->id, 'environment' => $this->zatca_environment],
            collect($fields)->mapWithKeys(fn ($companyField, $slotField) => [$slotField => $this->{$companyField}])->all()
        );

        $slot = ZatcaEnvironmentCredential::where('company_id', $this->id)->where('environment', $newEnvironment)->first();

        $this->fill(
            collect($fields)->mapWithKeys(fn ($companyField, $slotField) => [
                $companyField => match ($slotField) {
                    'onboarding_status' => $slot?->onboarding_status ?? 'not_started',
                    'icv_counter' => $slot?->icv_counter ?? 0,
                    default => $slot?->{$slotField},
                },
            ])->all()
        );
        $this->zatca_environment = $newEnvironment;
    }

    /**
     * Everything ZATCA Phase 2 onboarding needs from the company profile
     * before a CSR is worth generating — checked up front so a rejected
     * OTP/CSR at the Fatoora Portal (or a technically-valid-but-useless CSR)
     * doesn't surprise the user several steps in.
     *
     * @return array<int, array{key: string, label: string, ok: bool, hint: string}>
     */
    public function zatcaReadinessChecklist(): array
    {
        $vat = (string) $this->vat_number;
        $vatValid = (bool) preg_match('/^3\d{13}3$/', $vat);

        return [
            [
                'key' => 'vat_number',
                'label' => __('VAT registration number'),
                'ok' => $vatValid,
                'hint' => $vat === ''
                    ? __('Add your 15-digit VAT number in Settings.')
                    : __('Saudi VAT numbers are 15 digits, starting and ending with 3 (e.g. 300012345600003).'),
            ],
            [
                'key' => 'cr_number',
                'label' => __('Commercial registration (CR) number'),
                'ok' => filled($this->cr_number),
                'hint' => __('Add your CR number in Settings.'),
            ],
            [
                'key' => 'name',
                'label' => __('Legal company name'),
                'ok' => filled($this->name),
                'hint' => __('Add your registered company name in Settings.'),
            ],
            [
                'key' => 'street_name',
                'label' => __('Street name'),
                'ok' => filled($this->street_name ?: $this->address),
                'hint' => __('Add your street name in Settings → Address.'),
            ],
            [
                'key' => 'building_number',
                'label' => __('Building number'),
                'ok' => filled($this->building_number),
                'hint' => __('Add your 4-digit National Address building number in Settings → Address.'),
            ],
            [
                'key' => 'district',
                'label' => __('District'),
                'ok' => filled($this->district),
                'hint' => __('Add your district (neighborhood) in Settings → Address.'),
            ],
            [
                'key' => 'city',
                'label' => __('City'),
                'ok' => filled($this->city),
                'hint' => __('Add your city in Settings → Address.'),
            ],
            [
                'key' => 'postal_code',
                'label' => __('Postal code'),
                'ok' => filled($this->postal_code),
                'hint' => __('Add your 5-digit postal code in Settings → Address.'),
            ],
        ];
    }

    public function isZatcaReady(): bool
    {
        return collect($this->zatcaReadinessChecklist())->every(fn (array $check) => $check['ok']);
    }

    /**
     * Whether the per-item discount column is available on a sales
     * document. It follows the company setting, but a document that
     * already carries discounted lines keeps it (so switching the setting
     * off later can never silently change an existing document's prices
     * when it's edited).
     */
    public function allowsLineDiscounts(?\Illuminate\Database\Eloquent\Model $document = null): bool
    {
        if ($this->line_discounts_enabled) {
            return true;
        }

        return $document !== null && $document->items->contains(fn ($item) => method_exists($item, 'hasLineDiscount') && $item->hasLineDiscount());
    }
}
