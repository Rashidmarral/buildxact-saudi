<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A prepaid expense (asset spread into expense) or deferred revenue
 * (liability released into revenue) recognised in equal monthly shares.
 * The full period grid is stored up front so it is visible and the
 * rounding remainder is fixed on the last period.
 */
class AmortizationSchedule extends Model
{
    use BelongsToCompany;

    public const TYPE_PREPAID = 'prepaid_expense';

    public const TYPE_DEFERRED = 'deferred_revenue';

    protected $fillable = [
        'company_id', 'created_by', 'type', 'title', 'total_amount', 'start_date', 'periods',
        'balance_account_id', 'target_account_id', 'cost_center_id', 'status', 'notes',
    ];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'total_amount' => 'decimal:2'];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(AmortizationScheduleEntry::class)->orderBy('period_no');
    }

    public function balanceAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'balance_account_id');
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'target_account_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isPrepaid(): bool
    {
        return $this->type === self::TYPE_PREPAID;
    }

    public function postedAmount(): float
    {
        return round((float) $this->entries()->whereNotNull('posted_at')->sum('amount'), 2);
    }

    public function remainingAmount(): float
    {
        return round((float) $this->total_amount - $this->postedAmount(), 2);
    }

    /** Equal shares rounded to 2dp; the last period absorbs the rounding remainder. */
    public static function buildGrid(float $total, int $periods, \DateTimeInterface $start): array
    {
        $share = round($total / $periods, 2);
        $grid = [];
        $allocated = 0.0;

        for ($n = 1; $n <= $periods; $n++) {
            $amount = $n === $periods ? round($total - $allocated, 2) : $share;
            $allocated = round($allocated + $amount, 2);
            $grid[] = [
                'period_no' => $n,
                'period_date' => \Illuminate\Support\Carbon::instance($start)->addMonthsNoOverflow($n - 1)->toDateString(),
                'amount' => $amount,
            ];
        }

        return $grid;
    }

    /**
     * Posts one period: prepaid Dr expense / Cr prepaid asset;
     * deferred revenue Dr deferred liability / Cr revenue. Idempotent per
     * entry row via LedgerPostingService::post()'s (source_type, source_id).
     */
    public function postEntry(AmortizationScheduleEntry $entry): ?JournalEntry
    {
        $debit = $this->isPrepaid() ? $this->target_account_id : $this->balance_account_id;
        $credit = $this->isPrepaid() ? $this->balance_account_id : $this->target_account_id;
        $memo = $this->title.' ('.$entry->period_no.'/'.$this->periods.')';
        $amount = (float) $entry->amount;

        $journal = app(\App\Services\Accounting\LedgerPostingService::class)->post(
            $this->company, 'amortization', $entry->id,
            $memo, $entry->period_date,
            [
                ['account_id' => $debit, 'debit' => $amount, 'credit' => 0, 'memo' => $memo, 'cost_center_id' => $this->cost_center_id],
                ['account_id' => $credit, 'debit' => 0, 'credit' => $amount, 'memo' => $memo, 'cost_center_id' => $this->cost_center_id],
            ]
        );

        $entry->update(['journal_entry_id' => $journal?->id, 'posted_at' => now()]);

        if (! $this->entries()->whereNull('posted_at')->exists()) {
            $this->update(['status' => 'completed']);
        }

        return $journal;
    }
}
