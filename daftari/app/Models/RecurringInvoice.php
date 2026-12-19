<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecurringInvoice extends Model
{
    use BelongsToCompany;

    public const FREQUENCIES = ['weekly', 'monthly', 'quarterly', 'yearly'];

    protected $fillable = [
        'company_id', 'client_id', 'branch_id', 'salesperson_id', 'project_id', 'bank_account_id', 'created_by',
        'title', 'type', 'frequency', 'due_days', 'start_date', 'next_run_date', 'end_date', 'status',
        'discount_total', 'discount_type', 'discount_value', 'retention_rate', 'notes', 'customer_po', 'last_generated_at', 'generated_count', 'auto_issue', 'auto_email', 'last_auto_issue_note', 'uplift_percent', 'uplift_every_months', 'last_uplift_at',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'next_run_date' => 'date',
            'end_date' => 'date',
            'last_uplift_at' => 'date',
            'uplift_percent' => 'decimal:2',
            'last_generated_at' => 'datetime',
            'auto_issue' => 'boolean',
            'auto_email' => 'boolean',
        ];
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

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(Salesperson::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RecurringInvoiceItem::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * The next run date after $from, per this recurrence's frequency.
     * Used both to seed next_run_date on creation and to advance it after
     * each generation — kept as one method so the two never drift apart.
     */
    public function nextRunDateAfter(\DateTimeInterface $from): \Illuminate\Support\Carbon
    {
        $date = \Illuminate\Support\Carbon::instance($from);

        return match ($this->frequency) {
            'weekly' => $date->copy()->addWeek(),
            'quarterly' => $date->copy()->addMonths(3),
            'yearly' => $date->copy()->addYear(),
            default => $date->copy()->addMonth(),
        };
    }

    /**
     * Creates a real, draft Invoice + InvoiceItems from this template,
     * mirroring InvoiceController::store()'s computation exactly (same
     * totals/VAT/QR logic via Invoice::recalculateTotals()), then advances
     * this recurrence to its next run date (or marks it completed once
     * that would fall past end_date).
     */
    /**
     * Applies the contract price increase when its anniversary has arrived:
     * the template lines are repriced for good (so every later invoice starts
     * from the new prices) and the anniversary is recorded. One step per call,
     * even if several periods were missed. A fixed line discount is scaled with
     * the price so list - discount still equals the charged price.
     */
    public function applyUpliftIfDue(): bool
    {
        $percent = (float) $this->uplift_percent;
        $months = (int) $this->uplift_every_months;

        if ($percent <= 0 || $months < 1) {
            return false;
        }

        $base = $this->last_uplift_at ?? $this->start_date;

        if ($base->copy()->addMonthsNoOverflow($months)->gt($this->next_run_date)) {
            return false;
        }

        $factor = 1 + $percent / 100;

        \Illuminate\Support\Facades\DB::transaction(function () use ($factor) {
            foreach ($this->items as $line) {
                $line->update(array_filter([
                    'unit_price' => round((float) $line->unit_price * $factor, 2),
                    'list_price' => $line->list_price !== null ? round((float) $line->list_price * $factor, 2) : null,
                    'discount_value' => $line->discount_type === 'fixed' && $line->discount_value !== null
                        ? round((float) $line->discount_value * $factor, 2) : null,
                ], fn ($v) => $v !== null));
            }

            $this->update(['last_uplift_at' => $this->next_run_date->toDateString()]);
        });

        $this->unsetRelation('items');

        return true;
    }

    public function generateInvoice(): Invoice
    {
        $company = $this->company;
        $issueDate = $this->next_run_date;

        $this->applyUpliftIfDue();

        $invoice = \Illuminate\Support\Facades\DB::transaction(function () use ($company, $issueDate) {
            $invoice = Invoice::create([
                'company_id' => $this->company_id,
                'client_id' => $this->client_id,
                'branch_id' => $this->branch_id ?? $company->default_branch_id,
                'salesperson_id' => $this->salesperson_id,
                'project_id' => $this->project_id,
                'bank_account_id' => $this->bank_account_id,
                'created_by' => $this->created_by,
                'invoice_number' => $company->nextInvoiceNumber($this->branch_id),
                'type' => $this->type,
                'status' => 'draft',
                'issue_date' => $issueDate,
                'due_date' => $issueDate->copy()->addDays($this->due_days),
                'discount_type' => $this->discount_type,
                'discount_value' => $this->discount_value,
                'retention_rate' => $this->retention_rate,
                'retention_amount' => 0,
                'currency' => $company->currency,
                'notes' => $this->notes,
                'customer_po' => $company->customer_po_enabled ? $this->customer_po : null,
            ]);

            foreach ($this->items()->orderBy('sort_order')->get() as $sort => $templateItem) {
                // Snapshot the Arabic name/description from the Item as it
                // stands right now — this is the moment the real invoice is
                // actually created, not when the recurring template was set
                // up — so it freezes the same way a manually-created
                // invoice's line does (see InvoiceController::syncItems).
                $item = $templateItem->item_id ? \App\Models\Item::find($templateItem->item_id) : null;

                $line = new InvoiceItem([
                    'invoice_id' => $invoice->id,
                    'item_id' => $templateItem->item_id,
                    'unit_id' => $templateItem->unit_id,
                    'description' => $templateItem->description,
                    'name_ar' => $item?->name_ar,
                    'item_description' => $item?->description,
                    'quantity' => $templateItem->quantity,
                    'unit_price' => $templateItem->unit_price,
                    'list_price' => $templateItem->list_price,
                    'discount_type' => $templateItem->discount_type,
                    'discount_value' => $templateItem->discount_value,
                    // Audit finding INV-04: same cost snapshot as
                    // InvoiceController::syncItems() — frozen at the moment
                    // the real invoice is generated.
                    'unit_cost' => $item?->purchasePriceForUnit($templateItem->unit_id),
                    'vat_rate' => $templateItem->vat_rate,
                    'sort_order' => $sort,
                ]);
                $line->recalculate();
                $line->save();
            }

            $subtotal = $invoice->items()->get()->sum(fn ($item) => $item->quantity * $item->unit_price);
            $invoice->retention_amount = round($subtotal * ($this->retention_rate / 100), 2);
            $invoice->recalculateTotals();

            return $invoice;
        });

        AuditLog::record('recurring_invoice.generate', $invoice, __('Generated invoice :number from recurring invoice ":title"', [
            'number' => $invoice->invoice_number,
            'title' => $this->title,
        ]), $this->created_by);

        $nextRun = $this->nextRunDateAfter($this->next_run_date);

        $this->update([
            'last_generated_at' => now(),
            'generated_count' => $this->generated_count + 1,
            'next_run_date' => $nextRun,
            'status' => ($this->end_date && $nextRun->gt($this->end_date)) ? 'completed' : $this->status,
        ]);

        return $invoice;
    }
}
