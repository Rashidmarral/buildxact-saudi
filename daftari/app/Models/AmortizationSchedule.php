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
        'balance_account_id', 'target_account_id', 'overflow_account_id', 'prepaid_available', 'cost_center_id', 'status', 'notes',
    ];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'total_amount' => 'decimal:2', 'prepaid_available' => 'decimal:2'];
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

    /** Accrued-liability account that takes the part of each period the prepaid balance can no longer cover. */
    public function overflowAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'overflow_account_id');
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

    /**
     * Equal shares rounded to 2dp; the last period absorbs the rounding remainder.
     *
     * With $prepaidAvailable, each period draws on that prepaid balance first and
     * only the part it can no longer cover — "overflow_amount" — goes to the
     * accrued account, so the period where the prepaid runs out is split between
     * the two and every later one is all accrued.
     */
    public static function buildGrid(float $total, int $periods, \DateTimeInterface $start, ?float $prepaidAvailable = null): array
    {
        $share = round($total / $periods, 2);
        $grid = [];
        $allocated = 0.0;
        $pool = $prepaidAvailable === null ? null : round($prepaidAvailable, 2);

        for ($n = 1; $n <= $periods; $n++) {
            $amount = $n === $periods ? round($total - $allocated, 2) : $share;
            $allocated = round($allocated + $amount, 2);

            $overflow = 0.0;
            if ($pool !== null) {
                $fromPool = min($amount, $pool);
                $overflow = round($amount - $fromPool, 2);
                $pool = round($pool - $fromPool, 2);
            }

            $grid[] = [
                'period_no' => $n,
                'period_date' => \Illuminate\Support\Carbon::instance($start)->addMonthsNoOverflow($n - 1)->toDateString(),
                'amount' => $amount,
                'overflow_amount' => $overflow,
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

        // The part of this period the prepaid balance could not cover goes to the accrued account.
        $overflow = $this->overflow_account_id ? min(round((float) $entry->overflow_amount, 2), $amount) : 0.0;
        $fromBalance = round($amount - $overflow, 2);

        $lines = [['account_id' => $debit, 'debit' => $amount, 'credit' => 0, 'memo' => $memo, 'cost_center_id' => $this->cost_center_id]];
        if ($fromBalance > 0) {
            $lines[] = ['account_id' => $credit, 'debit' => 0, 'credit' => $fromBalance, 'memo' => $memo, 'cost_center_id' => $this->cost_center_id];
        }
        if ($overflow > 0) {
            $lines[] = ['account_id' => $this->overflow_account_id, 'debit' => 0, 'credit' => $overflow, 'memo' => $memo, 'cost_center_id' => $this->cost_center_id];
        }

        $journal = app(\App\Services\Accounting\LedgerPostingService::class)->post(
            $this->company, 'amortization', $entry->id,
            $memo, $entry->period_date,
            $lines
        );

        $entry->update(['journal_entry_id' => $journal?->id, 'posted_at' => now()]);

        if (! $this->entries()->whereNull('posted_at')->exists()) {
            $this->update(['status' => 'completed']);
        }

        return $journal;
    }
}
