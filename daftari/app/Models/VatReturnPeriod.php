<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VatReturnPeriod extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'created_by', 'period_start', 'period_end',
        'output_tax', 'input_tax_purchases', 'expense_tax', 'import_vat', 'reverse_charge_vat', 'boxes', 'net_recoverable_input_tax',
        'credit_brought_forward', 'amount_payable', 'credit_carried_forward',
        'cash_credit_brought_forward', 'cash_credit_carried_forward', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'output_tax' => 'decimal:2',
            'input_tax_purchases' => 'decimal:2',
            'expense_tax' => 'decimal:2',
            'import_vat' => 'decimal:2',
            'reverse_charge_vat' => 'decimal:2',
            'boxes' => 'array',
            'net_recoverable_input_tax' => 'decimal:2',
            'credit_brought_forward' => 'decimal:2',
            'amount_payable' => 'decimal:2',
            'credit_carried_forward' => 'decimal:2',
            'cash_credit_brought_forward' => 'decimal:2',
            'cash_credit_carried_forward' => 'decimal:2',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(VatReturnPeriodPayment::class);
    }

    public function totalPaid(): float
    {
        return (float) $this->payments()->sum('amount');
    }

    /**
     * What's still owed to ZATCA for this period after every recorded
     * SADAD payment — a return can be settled in more than one payment
     * (see VatReturnPeriodController::recordSadadPayment()), same as a
     * Bill's own balanceDue().
     */
    public function remainingBalance(): float
    {
        return round((float) $this->amount_payable - $this->totalPaid(), 2);
    }

    /**
     * "what other software doing this type?" — QuickBooks/Xero/Zoho let
     * a VAT/tax payment exceed the period's calculated amount and simply
     * carry the excess forward as a credit, rather than forcing an exact
     * match. This is that excess: cash actually remitted to ZATCA beyond
     * what this period's own figures said was owed — see
     * VatReturnPeriodController::recordSadadPayment(), which adds it onto
     * cash_credit_carried_forward the moment it happens.
     */
    public function overpaidAmount(): float
    {
        return round(max(0, $this->totalPaid() - (float) $this->amount_payable), 2);
    }

    /**
     * "here must show... credit forward as well" — credit_carried_forward
     * (unconsumed input tax) and cash_credit_carried_forward (an
     * overpaid SADAD payment) are kept as two separate stored fields
     * deliberately — see the cash_credit_* migration's own docblock —
     * but from the filer's point of view they're both just "credit I
     * have waiting for next period", so summary views show this total
     * rather than only ever displaying credit_carried_forward and
     * silently leaving the cash side out.
     */
    public function totalCreditCarriedForward(): float
    {
        return round((float) $this->credit_carried_forward + (float) $this->cash_credit_carried_forward, 2);
    }

    /**
     * The amount of this period's own input tax (plus whatever credit
     * was brought forward from the period before it — itself unconsumed
     * input tax still sitting in the VAT_INPUT account) that actually
     * offsets this period's output tax — see
     * LedgerPostingService::postVatReturnNetting(). Capped at output_tax:
     * input in excess of it isn't nettable this period, it remains a
     * recoverable debit balance in VAT_INPUT and becomes the next
     * period's credit_brought_forward instead (see amount_payable/
     * credit_carried_forward in VatReturnPeriodController::store(), which
     * this mirrors exactly — nettingAmount always equals output_tax minus
     * amount_payable).
     */
    public function nettingAmount(): float
    {
        return min((float) $this->output_tax, (float) $this->net_recoverable_input_tax + (float) $this->credit_brought_forward);
    }

    /**
     * The most recently filed period for this company that ends before
     * the given date — its credit_carried_forward is what the next
     * period's credit_brought_forward should default to, so the chain
     * never requires manually re-typing a figure that's already on file.
     */
    public static function latestBefore(int $companyId, $beforeDate): ?self
    {
        return static::where('company_id', $companyId)
            ->where('period_end', '<', $beforeDate)
            ->orderByDesc('period_end')
            ->first();
    }
}
