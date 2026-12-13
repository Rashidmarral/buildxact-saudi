<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Notifications\GenericNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A supplier bill that repeats (rent, subscriptions, leases). Each run
 * creates a DRAFT bill for the user to check against the supplier's actual
 * invoice and post — nothing reaches the ledger without that review.
 */
class RecurringBill extends Model
{
    use BelongsToCompany;

    public const FREQUENCIES = ['weekly', 'monthly', 'quarterly', 'yearly'];

    protected $fillable = [
        'company_id', 'supplier_id', 'created_by', 'title', 'frequency', 'start_date', 'next_run_date', 'end_date',
        'due_days', 'items', 'status', 'last_generated_at', 'generated_count',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', 'next_run_date' => 'date', 'end_date' => 'date',
            'items' => 'array', 'last_generated_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function nextRunDateAfter(\DateTimeInterface $from): Carbon
    {
        $date = Carbon::instance($from);

        return match ($this->frequency) {
            'weekly' => $date->copy()->addWeek(),
            'quarterly' => $date->copy()->addMonthsNoOverflow(3),
            'yearly' => $date->copy()->addYear(),
            default => $date->copy()->addMonthNoOverflow(),
        };
    }

    /** Creates the draft bill for next_run_date and advances (or completes) the schedule. */
    public function generateBill(): Bill
    {
        $company = $this->company;
        $billDate = $this->next_run_date;

        $bill = DB::transaction(function () use ($company, $billDate) {
            $bill = Bill::create([
                'company_id' => $this->company_id,
                'supplier_id' => $this->supplier_id,
                'branch_id' => $company->default_branch_id,
                'created_by' => $this->created_by,
                'bill_number' => $company->nextBillNumber(),
                'status' => 'draft',
                'bill_date' => $billDate,
                'due_date' => $billDate->copy()->addDays($this->due_days),
                'discount_type' => 'fixed',
                'discount_value' => 0,
                'currency' => $company->currency,
                'exchange_rate' => 1,
                'notes' => __('Generated from recurring bill ":title"', ['title' => $this->title]),
            ]);

            foreach (array_values($this->items) as $sort => $row) {
                $line = new BillItem([
                    'bill_id' => $bill->id,
                    'account_id' => $row['account_id'] ?? null,
                    'description' => $row['description'],
                    'quantity' => $row['quantity'],
                    'unit_price' => $row['unit_price'],
                    'vat_rate' => $row['vat_rate'] ?? TaxRate::defaultRate($company->id),
                    'sort_order' => $sort,
                ]);
                $line->recalculate();
                $line->save();
            }

            $bill->recalculateTotals();

            $next = $this->nextRunDateAfter($billDate);
            $this->update([
                'next_run_date' => $next,
                'last_generated_at' => now(),
                'generated_count' => $this->generated_count + 1,
                'status' => $this->end_date && $next->gt($this->end_date) ? 'completed' : $this->status,
            ]);

            return $bill;
        });

        AuditLog::record('recurring_bill.generate', $bill, __('Generated draft bill :number from recurring bill ":title"', ['number' => $bill->bill_number, 'title' => $this->title]), $this->created_by, null, null, $this->company_id);

        User::where('company_id', $this->company_id)->get()
            ->filter(fn (User $u) => $u->id === $this->created_by || $u->isOwner())
            ->each(fn (User $u) => $u->notify(new GenericNotification(
                category: 'reminders',
                title: __('Draft bill ready to review'),
                body: __(':title — :number', ['title' => $this->title, 'number' => $bill->bill_number]),
                url: route('app.bills.show', $bill),
                icon: 'bills',
            )));

        return $bill;
    }
}
