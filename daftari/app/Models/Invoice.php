<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\ComputesDiscount;
use App\Services\ZatcaQrGenerator;
use App\Support\DocumentPartySnapshot;
use App\Support\DocumentSellerSnapshot;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Invoice extends Model
{
    use BelongsToCompany, \App\Models\Concerns\RestrictedToUserBranch, ComputesDiscount, SoftDeletes;
    use \App\Models\Concerns\TracksCustomerViews;

    /**
     * "i need it shows ... bill number is 12 and the id is showing 21" —
     * every document-style model routes by its own user-facing number
     * instead of the internal auto-increment id, so a URL reads the same
     * number the document itself shows. Safe here specifically because
     * invoice_number is already unique per company (see the invoices
     * table migration) and every query already goes through
     * BelongsToCompany's own company scope.
     */
    public function getRouteKeyName(): string
    {
        return 'invoice_number';
    }

    protected $fillable = [
        'company_id', 'client_id', 'quotation_id', 'sales_order_id', 'applies_prepayment_invoice_id', 'branch_id', 'salesperson_id', 'project_id', 'machinery_asset_id', 'created_by', 'invoice_number', 'type',
        'status', 'issue_date', 'due_date', 'subtotal', 'discount_total', 'discount_type', 'discount_value', 'retention_rate', 'retention_amount',
        'vat_total', 'total', 'amount_paid', 'currency', 'exchange_rate', 'notes', 'qr_code', 'bank_account_id', 'warehouse_id', 'stock_deducted', 'customer_po', 'is_imported', 'import_batch_id', 'early_discount_percent', 'early_discount_days',
        'last_reminder_sent_at', 'last_reminder_tier', 'disputed_at', 'dispute_reason', 'disputed_by', 'late_fee_invoice_id', 'late_fee_for_invoice_id', 'approved_by', 'approved_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'first_viewed_at' => 'datetime', 'last_viewed_at' => 'datetime', 'disputed_at' => 'datetime',
            'issue_date' => 'date',
            'due_date' => 'date',
            'stock_deducted' => 'boolean',
            'is_imported' => 'boolean',
            'last_reminder_sent_at' => 'datetime',
            'due_reminder_sent_at' => 'datetime',
            'last_reminder_tier' => 'integer',
            'approved_at' => 'datetime',
            'party_snapshot' => 'array',
            'seller_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Deliberately not mass-assignable (not in $fillable) — this is
        // the token that makes the public "view & pay" link work, so it
        // must only ever come from the server, never from request input.
        static::creating(function (Invoice $invoice) {
            if (empty($invoice->public_token)) {
                $invoice->public_token = Str::random(40);
            }
        });
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, ['sent', 'partially_paid'], true)
            && $this->due_date
            && $this->due_date->isPast()
            && $this->balanceDue() > 0.0;
    }

    public function daysOverdue(): int
    {
        return $this->due_date ? max(0, (int) $this->due_date->diffInDays(now(), true)) : 0;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(Salesperson::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    /**
     * The advance (ZATCA type-386) tax invoice this invoice settles, if
     * any — see ZatcaXmlGenerator::generate()'s $appliedPrepayment
     * handling and the add_applies_prepayment_invoice_id_to_invoices_table
     * migration.
     */
    public function appliesPrepaymentInvoice(): BelongsTo
    {
        return $this->belongsTo(PrepaymentInvoice::class, 'applies_prepayment_invoice_id');
    }

    /** The payment-plan stage this invoice was generated for, if any. */
    public function paymentPlanStage(): HasOne
    {
        return $this->hasOne(QuotationPaymentPlanStage::class, 'invoice_id');
    }

    public function machinery(): BelongsTo
    {
        return $this->belongsTo(MachineryAsset::class, 'machinery_asset_id');
    }

    public function installments(): HasMany
    {
        return $this->hasMany(InvoiceInstallment::class)->orderBy('due_date')->orderBy('sort_order');
    }

    /**
     * Audit finding MEDIUM-16: a payment schedule is purely informational
     * — payments still land as one running total against amount_paid (no
     * per-installment allocation/FK), so "paid so far" per installment is
     * derived here by walking the schedule in due-date order and applying
     * amount_paid against each one until it runs out, oldest first.
     */
    public function installmentSchedule(): Collection
    {
        $remaining = (float) $this->amount_paid;

        return $this->installments->map(function (InvoiceInstallment $installment) use (&$remaining) {
            $paid = min((float) $installment->amount, max(0, $remaining));
            $remaining -= $paid;

            return (object) [
                'installment' => $installment,
                'paid_amount' => round($paid, 2),
                'status' => $paid >= (float) $installment->amount - 0.01
                    ? 'paid'
                    : ($paid > 0 ? 'partial' : 'pending'),
            ];
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function invoicePayments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    public function zatcaInvoiceLogs(): HasMany
    {
        return $this->hasMany(ZatcaInvoiceLog::class);
    }

    /**
     * Audit finding ZATCA-01 (see InvoiceController::blockedByMissingClearance()
     * for the original, controller-only version of this check): a standard
     * (B2B) tax invoice is regulated under ZATCA's Clearance Model — the
     * government must cryptographically clear it BEFORE it reaches the
     * buyer. True means every customer-facing delivery channel (public
     * view/pay/PDF, email) must refuse to hand this invoice over; it does
     * NOT mean the invoice can't be marked "sent" internally — doSend()
     * itself is what kicks off the ZATCA submission in the first place, so
     * gating that too would make clearance impossible to ever reach. Only
     * applies once the company has actually turned on B2B sync and
     * finished onboarding; a company that hasn't isn't under this
     * obligation in the first place.
     */
    public function requiresZatcaClearanceBeforeDelivery(): bool
    {
        $company = $this->company;

        if ($this->type !== 'standard' || ! $company->zatca_sync_b2b || ! $company->isZatcaOnboarded()) {
            return false;
        }

        return ! $this->zatcaInvoiceLogs()->where('status', 'cleared')->exists();
    }

    /**
     * QA audit finding: pdfData()['doc']['party'] used to be a live join
     * to the Client record, so editing a client's name/address after an
     * invoice was sent silently rewrote that invoice's historical PDF and
     * public customer-facing page. Freezes the buyer's details into
     * party_snapshot the moment this invoice is actually issued — called
     * from InvoiceController::doSend(), the one place every "mark this
     * invoice sent" path funnels through. Deliberately a no-op once a
     * snapshot already exists (party_snapshot is not mass-assignable, so
     * the only way to reach this a second time is a resend of an
     * already-sent invoice) — the FIRST issuance is the one that must be
     * preserved, not whatever client data happens to exist on a later
     * resend.
     */
    public function capturePartySnapshot(): void
    {
        $dirty = false;

        if ($this->party_snapshot === null && $this->client) {
            $client = $this->client;

            $this->party_snapshot = [
                'name' => $client->name,
                'name_ar' => $client->name_ar,
                'vat_number' => $client->vat_number,
                'cr_number' => $client->cr_number,
                'building_number' => $client->building_number,
                'street_name' => $client->street_name,
                'district' => $client->district,
                'city' => $client->city,
                'state' => $client->state,
                'country' => $client->country,
                'postal_code' => $client->postal_code,
                'email' => $client->email,
                'document_language' => $client->document_language,
                'additional_id_type' => $client->additional_id_type,
                'additional_id_number' => $client->additional_id_number,
            ];
            $dirty = true;
        }

        // QA follow-up finding: the buyer's details were frozen here
        // (above) but the seller's (this invoice's own issuing company)
        // were not — editing the company's own profile after an invoice
        // was sent silently rewrote that invoice's historical PDF, and
        // disagreed with whatever ZatcaXmlGenerator/pdfData() had
        // already shown for the buyer side of the same document. Same
        // idempotency guard, same "first issuance wins" reasoning.
        if ($this->seller_snapshot === null && $this->company) {
            $company = $this->company;

            $this->seller_snapshot = [
                'name' => $company->name,
                'name_ar' => $company->name_ar,
                'vat_number' => $company->vat_number,
                'cr_number' => $company->cr_number,
                'address' => $company->address,
                'building_number' => $company->building_number,
                'street_name' => $company->street_name,
                'district' => $company->district,
                'city' => $company->city,
                'postal_code' => $company->postal_code,
                'additional_number' => $company->additional_number,
                'phone' => $company->phone,
                'email' => $company->email,
                'logo_path' => $company->logo_path,
                'stamp_path' => $company->stamp_path,
                'stamp_size' => $company->stamp_size,
            ];
            $dirty = true;
        }

        if ($dirty) {
            $this->save();
        }
    }

    /**
     * What pdfData()/the public invoice page should actually display as
     * the buyer — the frozen snapshot once this invoice has been issued
     * and captured one (see capturePartySnapshot()), otherwise the live
     * Client record. A still-draft invoice (being previewed before it's
     * ever sent) deliberately keeps showing live client data — nothing
     * is "historical" yet, so it should reflect edits exactly like every
     * other still-draft field does.
     */
    public function partyForDocument(): DocumentPartySnapshot|Client|null
    {
        if ($this->party_snapshot !== null) {
            return new DocumentPartySnapshot($this->party_snapshot);
        }

        return $this->client;
    }

    /**
     * Just the buyer's name, for places that only ever show a name (search
     * results, report rows, notification text) rather than a full party —
     * those don't need partyForDocument()'s richer object, just something
     * that never crashes once client_id can be null (see the migration
     * that made it nullable, for the super-admin company data reset tool
     * deleting a client a kept invoice still references). Prefers the
     * live client's current name over the frozen snapshot for a
     * still-open invoice, same as partyForDocument() does.
     */
    public function displayClientName(): string
    {
        return $this->client?->name ?? ($this->party_snapshot['name'] ?? null) ?? __('Deleted client');
    }

    /**
     * Seller-side counterpart to partyForDocument() — see
     * capturePartySnapshot() for why pdfData() and ZatcaXmlGenerator
     * both need to go through this rather than reading $this->company
     * directly once an invoice has actually been issued.
     */
    public function sellerForDocument(): DocumentSellerSnapshot|Company|null
    {
        if ($this->seller_snapshot !== null) {
            return new DocumentSellerSnapshot($this->seller_snapshot);
        }

        return $this->company;
    }

    public function deliveryNotes(): HasMany
    {
        return $this->hasMany(DeliveryNote::class);
    }

    public function hasUndeliveredItems(): bool
    {
        return $this->items->sum(fn (InvoiceItem $item) => $item->remainingQuantity()) > 0.004;
    }

    public function writeOffs(): HasMany
    {
        return $this->hasMany(InvoiceWriteOff::class);
    }

    /** Active bad-debt write-offs, in the invoice's own currency. */
    public function writtenOffTotal(): float
    {
        return (float) $this->writeOffs->where('status', 'active')->sum('amount');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function debitNotes(): HasMany
    {
        return $this->hasMany(DebitNote::class);
    }

    /**
     * QA follow-up finding: this queried fresh every call via
     * creditNotes() (the relation builder), so every balanceDue() call —
     * one per row on the invoice list and in the CSV export — issued its
     * own SUM query even when the caller had already eager-loaded
     * creditNotes. Reading the relation as a property instead uses
     * whatever's already loaded (summing in PHP) and still transparently
     * lazy-loads-and-caches on first access otherwise — correct either
     * way, and free of charge wherever eager loading is set up (see
     * InvoiceController::index()'s $query).
     */
    /**
     * Retention still held back on an issued invoice: the customer pays the
     * ordinary part first, so whatever is left unpaid (up to the retention
     * amount) is the retention not yet released.
     */
    public function retentionOutstanding(): float
    {
        if ((float) $this->retention_amount <= 0 || ! in_array($this->status, ['sent', 'partially_paid', 'overdue'], true)) {
            return 0.0;
        }

        return round(max(0.0, min((float) $this->retention_amount, $this->balanceDue())), 2);
    }

    public function creditedTotal(): float
    {
        return (float) $this->creditNotes->where('status', 'issued')->sum('total');
    }

    public function debitedTotal(): float
    {
        return (float) $this->debitNotes->where('status', 'issued')->sum('total');
    }

    /** Offer terms printed on the invoice, e.g. "2% discount if paid within 10 days (by 2026-05-12)". */
    public function earlyDiscountTerms(): ?string
    {
        if (! $this->company?->early_payment_discount_enabled || (float) $this->early_discount_percent <= 0 || (int) $this->early_discount_days <= 0) {
            return null;
        }

        return __(':percent% discount if paid within :days days (by :date).', [
            'percent' => rtrim(rtrim(number_format((float) $this->early_discount_percent, 2), '0'), '.'),
            'days' => (int) $this->early_discount_days,
            'date' => $this->earlyDiscountDeadline()?->format('Y-m-d'),
        ]);
    }

    public function earlyDiscountDeadline(): ?\Illuminate\Support\Carbon
    {
        return $this->issue_date && (int) $this->early_discount_days > 0
            ? \Illuminate\Support\Carbon::parse($this->issue_date)->addDays((int) $this->early_discount_days)
            : null;
    }

    /** The offer can still be taken: terms exist, the deadline has not passed, nothing is paid or credited yet. */
    public function earlyDiscountAvailable(): bool
    {
        return $this->earlyDiscountTerms() !== null
            && in_array($this->status, ['sent', 'partially_paid'], true)
            && ! $this->earlyDiscountDeadline()->endOfDay()->isPast()
            && (float) $this->amount_paid <= 0.004
            && $this->creditedTotal() <= 0.004
            && $this->balanceDue() > 0.01;
    }

    /** Notes as printed: the customer's own notes plus the early-payment offer, when there is one. */
    public function notesForPrint(): ?string
    {
        $terms = $this->earlyDiscountTerms();

        return $terms ? trim(($this->notes ? $this->notes."\n" : '').$terms) : $this->notes;
    }

    public function remainingCreditableTotal(): float
    {
        return round((float) $this->total - $this->creditedTotal(), 2);
    }

    public function depositApplications(): HasMany
    {
        return $this->hasMany(CustomerDepositApplication::class);
    }

    public function depositAppliedTotal(): float
    {
        return (float) $this->depositApplications->sum('amount');
    }

    public function advanceCreditApplications(): HasMany
    {
        return $this->hasMany(AdvanceCreditApplication::class);
    }

    public function advanceCreditAppliedTotal(): float
    {
        return (float) $this->advanceCreditApplications->sum('total');
    }

    /** Partial draw-downs of a genuine 386 Prepayment Invoice against this invoice — see PrepaymentInvoice::applications(). */
    public function prepaymentInvoiceApplications(): HasMany
    {
        return $this->hasMany(PrepaymentInvoiceApplication::class);
    }

    public function prepaymentAppliedTotal(): float
    {
        $fullFk = $this->appliesPrepaymentInvoice ? (float) $this->appliesPrepaymentInvoice->total : 0.0;

        return $fullFk + (float) $this->prepaymentInvoiceApplications->sum('total');
    }

    /**
     * Mirrors advanceCreditExtraRows() for the genuine, ZATCA-386-backed
     * mechanism — one row for the simple full-amount case
     * (applies_prepayment_invoice_id), plus one per partial
     * PrepaymentInvoiceApplication row.
     */
    public function prepaymentExtraRows(): array
    {
        $rows = [];

        if ($this->appliesPrepaymentInvoice) {
            $rows[] = ['label' => __('Less: Prepayment — :number', ['number' => $this->appliesPrepaymentInvoice->prepayment_number]), 'value' => -$this->appliesPrepaymentInvoice->total, 'variant' => 'red'];
        }

        foreach ($this->prepaymentInvoiceApplications->load('prepaymentInvoice') as $application) {
            $rows[] = ['label' => __('Less: Prepayment — :number', ['number' => $application->prepaymentInvoice->prepayment_number]), 'value' => -$application->total, 'variant' => 'red'];
        }

        return $rows;
    }

    /**
     * "can we do this in our accounting system" — a completed-works
     * invoice crediting part of an earlier advance against itself, line
     * by line, the way a real reconciliation statement shows it:
     * Completed work total / Less: <portion> — <source invoice> / ...
     * Balance after these advance adjustments. Mirrors
     * Quotation::paymentExtraRows()'s own doc comment — rendered via
     * $doc['extra_rows'], the same mechanism already used for every
     * other "Paid" / "Balance due" row, so it shows up on every print
     * layout with no layout-specific work.
     */
    public function advanceCreditExtraRows(): array
    {
        return $this->advanceCreditApplications
            ->load('portion.advanceCredit.sourceInvoice')
            ->map(function (AdvanceCreditApplication $application) {
                $portion = $application->portion;
                $source = $portion->advanceCredit->sourceInvoice;
                $label = __('Less: :portion', ['portion' => $portion->description]);

                if ($source) {
                    $label .= ' — '.$source->invoice_number;
                }

                return ['label' => $label, 'value' => -$application->total, 'variant' => 'red'];
            })
            ->values()
            ->all();
    }

    /**
     * True once ZATCA has cleared (B2B) or reported (B2C) this invoice —
     * at that point the document is part of an immutable tax record and
     * ZATCA no longer allows edits. The only compliant way to correct a
     * locked invoice is a Credit Note referencing it.
     */
    public function isZatcaLocked(): bool
    {
        return $this->zatcaInvoiceLogs()->whereIn('status', ['cleared', 'reported'])->exists();
    }

    /**
     * Why this invoice can't be synced to ZATCA right now, or null if it
     * can — mirrors ZatcaSyncService::pendingInvoices()'s filter criteria
     * for a single invoice, so the invoice page can offer (or explain the
     * absence of) a direct "Sync with ZATCA" action instead of only
     * surfacing eligible invoices in the ZATCA dashboard's pending list.
     */
    public function zatcaSyncBlockedReason(): ?string
    {
        if ($this->isZatcaLocked()) {
            return null;
        }

        $company = $this->company;

        if (! $company->isZatcaOnboarded()) {
            return __('Complete ZATCA onboarding before syncing invoices.');
        }

        if ($this->status === 'pending_approval') {
            return __('This invoice is awaiting approval — it can be synced to ZATCA once it is approved.');
        }

        if (in_array($this->status, ['draft', 'cancelled'], true)) {
            return __('Send this invoice before it can be synced to ZATCA.');
        }

        if ($this->currency !== $company->currency) {
            return __('ZATCA sync only supports invoices in your base currency (:currency).', ['currency' => $company->currency]);
        }

        if ($this->type === 'standard' && ! $company->zatca_sync_b2b) {
            return __('Standard (B2B) ZATCA sync is turned off in your ZATCA settings.');
        }

        if ($this->type === 'simplified' && ! $company->zatca_sync_b2c) {
            return __('Simplified (B2C) ZATCA sync is turned off in your ZATCA settings.');
        }

        return null;
    }

    /** Statuses of an invoice that has not been issued, so it is in no ledger, VAT return or ZATCA submission. */
    public const NOT_ISSUED_STATUSES = ['draft', 'cancelled', 'pending_approval'];

    /** Only invoices that have actually been issued (not draft, cancelled or still awaiting approval). */
    public function scopeIssued(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('status'), self::NOT_ISSUED_STATUSES);
    }

    public function recalculateTotals(): void
    {
        $items = $this->items;

        $this->subtotal = $items->sum(fn ($item) => round($item->quantity * $item->unit_price, 2));
        $this->discount_total = $this->computeDiscountTotal($this->subtotal);
        $this->vat_total = $this->discountedVatTotal($this->subtotal, $items->sum('vat_amount'), $this->discount_total);
        $this->total = $this->subtotal - $this->discount_total + $this->vat_total;
        $this->amount_paid = $this->invoicePayments()->sum('amount');

        // The QR's own timestamp (ZATCA business rule KSA-25) must match
        // this document's IssueDate/IssueTime once it's actually submitted
        // — ZatcaXmlGenerator pairs issue_date's calendar date with
        // created_at's real time of day, so the QR has to encode that
        // exact same combination, not issue_date alone (always midnight).
        $issuedAt = $this->issue_date
            ? Carbon::parse($this->issue_date->format('Y-m-d').' '.($this->created_at ?? now('UTC'))->format('H:i:s'))
            : now();

        $this->qr_code = $this->company->isZatcaQrEnabled()
            ? ZatcaQrGenerator::generate(
                $this->company->name,
                (string) $this->company->vat_number,
                $issuedAt,
                (float) $this->total,
                (float) $this->vat_total
            )
            : null;

        $this->save();
    }

    /**
     * A credit note issued against this invoice reduces what the client
     * actually still owes — it previously didn't, since this only
     * subtracted amount_paid, leaving a credited invoice's displayed
     * balance wrong (the exact CreditNoteController eligibility check,
     * remainingCreditableTotal(), already accounted for credits; this
     * did not).
     */
    public function balanceDue(): float
    {
        return round((float) $this->total + $this->debitedTotal() - (float) $this->amount_paid - $this->creditedTotal() - $this->writtenOffTotal() - $this->depositAppliedTotal() - $this->advanceCreditAppliedTotal() - $this->prepaymentAppliedTotal(), 2);
    }

    public function isFullyPaid(): bool
    {
        return $this->balanceDue() <= 0.0;
    }

    /**
     * The multiplier that turns an amount in this document's own currency
     * into the company's base currency: its booking exchange rate for a
     * foreign-currency document, 1 for one already in the base currency.
     * Pass the base currency when it is already known to avoid loading the
     * company for every document in a list.
     */
    public function rateToBase(?string $baseCurrency = null): float
    {
        $baseCurrency ??= $this->company?->currency;

        if (! $this->currency || $this->currency === $baseCurrency) {
            return 1.0;
        }

        return (float) $this->exchange_rate ?: 1.0;
    }

    public function totalInBase(?string $baseCurrency = null): float
    {
        return round((float) $this->total * $this->rateToBase($baseCurrency), 2);
    }

    public function balanceDueInBase(?string $baseCurrency = null): float
    {
        return round($this->balanceDue() * $this->rateToBase($baseCurrency), 2);
    }

    /**
     * subtotal/vat_total/total are stored in this invoice's own
     * currency — exactly the same conversion LedgerPostingService
     * already applies before any amount reaches a journal line (the
     * Chart of Accounts, and therefore every GL-based report, is always
     * in the company's base currency). Any report that sums this
     * invoice's amounts alongside other documents without first either
     * filtering to one currency or converting through this must use
     * these instead of the raw attributes, or it silently blends two
     * different currencies' raw numbers into one meaningless total.
     */
    public function baseCurrencySubtotal(): float
    {
        return round((float) $this->subtotal * ((float) $this->exchange_rate ?: 1.0), 2);
    }

    public function baseCurrencyVatTotal(): float
    {
        return round((float) $this->vat_total * ((float) $this->exchange_rate ?: 1.0), 2);
    }

    public function baseCurrencyTotal(): float
    {
        return round((float) $this->total * ((float) $this->exchange_rate ?: 1.0), 2);
    }

    /**
     * Shared data shape for rendering this invoice through
     * documents.print.pdf — used by InvoiceController::downloadPdf()/
     * emailInvoice(), and by PlatformInvoiceService for the platform's own
     * real ZATCA subscription invoices, so both paths render through the
     * exact same tested template rather than two parallel PDF layouts.
     */
    public function pdfData(): array
    {
        $this->loadMissing('items.item', 'items.taxRate', 'client', 'bankAccount', 'advanceCreditApplications.portion.advanceCredit.sourceInvoice', 'appliesPrepaymentInvoice', 'prepaymentInvoiceApplications.prepaymentInvoice');

        $bankAccount = $this->bankAccount ?? $this->company->defaultBankAccount();

        $doc = [
            'type_label' => $this->type === 'simplified' ? __('Simplified tax invoice') : __('Standard tax invoice'),
            'type_label_ar' => $this->type === 'simplified' ? 'فاتورة ضريبية مبسّطة' : 'فاتورة ضريبية عادية',
            'number' => $this->invoice_number,
            'date_label' => __('Issued'),
            'date' => $this->issue_date,
            // The same instant ZatcaXmlGenerator uses for cbc:IssueTime
            // (and the QR code built from it) — issue_date itself is a
            // date-only column, so this is the only real "issue time"
            // this invoice has.
            'issue_time' => $this->created_at,
            'date2_label' => __('Due'),
            'date2_label_ar' => 'الاستحقاق',
            'date2' => $this->due_date,
            'party_label' => __('Bill to'),
            'party_label_ar' => 'العميل',
            'party' => $this->partyForDocument(),
            'qr_code' => $this->qr_code,
            'zatca_status' => $this->zatcaInvoiceLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->value('status'),
            'payment_status' => $this->status,
            // Only the sage_classic/retail_classic layouts show this — a
            // single "Payment Type" field makes sense there the way it
            // doesn't for a running itemized payment history (removed
            // from every layout — see the "payment display" fix). The
            // most recent recorded payment's method, or null once nothing
            // has been recorded yet (those layouts simply omit the row).
            'payment_method' => InvoicePayment::methodLabel($this->invoicePayments()->latest('id')->value('method')),
            'lines' => $this->items,
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'discount_total' => $this->discount_total,
            'discount_percent' => $this->discount_type === 'percentage' ? $this->discount_value : null,
            'line_discount_total' => round((float) $this->items->sum(fn ($item) => $item->lineDiscountTotal()), 2),
            'vat_total' => $this->vat_total,
            'total' => $this->total,
            'extra_rows' => array_merge(
                array_values(array_filter([
                    $this->currency !== $this->company->currency ? [
                        'label' => __(':currency equivalent (rate :rate)', ['currency' => $this->company->currency, 'rate' => rtrim(rtrim(number_format($this->exchange_rate, 6), '0'), '.')]),
                        'value' => round($this->total * $this->exchange_rate, 2),
                        'currency' => $this->company->currency,
                    ] : null,
                    $this->retention_amount > 0 ? [
                        'label' => __('Retention held').' ('.rtrim(rtrim(number_format($this->retention_rate, 2), '0'), '.').'%)',
                        'value' => $this->retention_amount,
                    ] : null,
                ])),
                $this->advanceCreditExtraRows(),
                $this->prepaymentExtraRows(),
                array_values(array_filter([
                    $this->amount_paid > 0 ? ['label' => __('Paid'), 'label_ar' => 'المدفوع', 'value' => $this->amount_paid, 'emphasis' => true, 'variant' => 'green'] : null,
                    Money::balanceRow($this->balanceDue()),
                ])),
            ),
            'bank_account' => $bankAccount,
            'salesperson' => $this->salesperson,
            'notes' => $this->notesForPrint(),
            'customer_po' => $this->company->customer_po_enabled ? $this->customer_po : null,
        ];

        return [
            'doc' => $doc,
            'company' => $this->sellerForDocument(),
            'template' => $this->company->templateFor('invoice', $this->client),
        ];
    }
}
