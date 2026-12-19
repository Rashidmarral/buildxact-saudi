<?php

namespace App\Models;

use App\Http\Controllers\User\PaymentVoucherController;
use App\Models\Concerns\BelongsToCompany;
use App\Notifications\GenericNotification;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A payment that repeats (rent, instalments, retainers). Each run creates a
 * normal payment voucher: posted straight away, or held for approval when the
 * amount reaches the company's payment-voucher approval threshold.
 */
class RecurringPaymentVoucher extends Model
{
    use BelongsToCompany;

    public const FREQUENCIES = ['weekly', 'monthly', 'quarterly', 'yearly'];

    public const METHODS = ['bank_transfer', 'cash', 'card'];

    protected $fillable = [
        'company_id', 'bank_account_id', 'supplier_id', 'counter_account_id', 'created_by', 'title', 'payee_name',
        'amount', 'method', 'reference', 'notes', 'frequency', 'start_date', 'next_run_date', 'end_date',
        'status', 'last_generated_at', 'generated_count',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'start_date' => 'date', 'next_run_date' => 'date', 'end_date' => 'date',
            'last_generated_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counter_account_id');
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

    /**
     * Creates the voucher for next_run_date and advances (or completes) the
     * schedule. A locked period or any posting failure rolls the whole run
     * back, so the schedule keeps its date and retries next time.
     */
    public function generateVoucher(): PaymentVoucher
    {
        $company = $this->company;
        $runDate = $this->next_run_date;
        $requiresApproval = $company->paymentVoucherRequiresApproval((float) $this->amount);

        $voucher = DB::transaction(function () use ($company, $runDate, $requiresApproval) {
            $voucher = PaymentVoucher::create([
                'company_id' => $this->company_id,
                'bank_account_id' => $this->bank_account_id,
                'party_type' => $this->supplier_id ? 'supplier' : 'manual',
                'supplier_id' => $this->supplier_id,
                'counter_account_id' => $this->counter_account_id,
                'created_by' => $this->created_by,
                'voucher_number' => $company->nextPaymentVoucherNumber(),
                'date' => $runDate,
                'payee_name' => $this->payee_name,
                'party_name_ar' => $this->supplier?->name_ar,
                'party_vat_number' => $this->supplier?->vat_number,
                'party_phone' => $this->supplier?->phone,
                'party_email' => $this->supplier?->email,
                'party_address' => $this->supplier?->address,
                'amount' => $this->amount,
                'wht_amount' => 0,
                'method' => $this->method,
                'reference' => $this->reference,
                'notes' => trim(($this->notes ? $this->notes."\n" : '').__('Generated from recurring payment ":title"', ['title' => $this->title])),
                'status' => $requiresApproval ? 'pending_approval' : 'issued',
            ]);

            if ($requiresApproval) {
                AuditLog::record('payment_voucher.create_pending', $voucher, __('Submitted payment voucher :number for approval (amount :amount)', ['number' => $voucher->voucher_number, 'amount' => $voucher->amount]), $this->created_by, null, null, $this->company_id);
            } else {
                app(PaymentVoucherController::class)->settleBillAndPost($voucher, app(LedgerPostingService::class));
            }

            $next = $this->nextRunDateAfter($runDate);
            $this->update([
                'next_run_date' => $next,
                'last_generated_at' => now(),
                'generated_count' => $this->generated_count + 1,
                'status' => $this->end_date && $next->gt($this->end_date) ? 'completed' : $this->status,
            ]);

            return $voucher;
        });

        AuditLog::record('recurring_payment.generate', $voucher, __('Generated payment voucher :number from recurring payment ":title"', ['number' => $voucher->voucher_number, 'title' => $this->title]), $this->created_by, null, null, $this->company_id);

        User::where('company_id', $this->company_id)->get()
            ->filter(fn (User $u) => $u->id === $this->created_by || $u->isOwner())
            ->each(fn (User $u) => $u->notify(new GenericNotification(
                category: 'reminders',
                title: $requiresApproval ? __('Recurring payment waiting for approval') : __('Recurring payment posted'),
                body: __(':title — :number', ['title' => $this->title, 'number' => $voucher->voucher_number]),
                url: route('app.payment-vouchers.show', $voucher),
                icon: 'bank',
            )));

        return $voucher;
    }
}
