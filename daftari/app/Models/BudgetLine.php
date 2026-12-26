<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BudgetLine extends Model
{
    protected $fillable = ['budget_id', 'account_id', 'amount', 'alert_level', 'monthly_amounts'];

    protected function casts(): array
    {
        return ['monthly_amounts' => 'array'];
    }

    public function isPhased(): bool
    {
        return is_array($this->monthly_amounts) && count($this->monthly_amounts) === 12;
    }

    /** Budget for month 1..12: the phased figure, or an even twelfth of the annual amount. */
    public function monthAmount(int $month): float
    {
        return $this->isPhased()
            ? (float) $this->monthly_amounts[$month - 1]
            : round((float) $this->amount / 12, 2);
    }

    /**
     * What this line budgets for [from, to] within its fiscal year. A phased
     * line counts each month by the share of its days that fall in the range;
     * an unphased line keeps the long-standing behaviour of showing the full
     * annual amount, so existing budgets read exactly as before.
     */
    public function budgetedBetween(string $from, string $to, int $year): float
    {
        if (! $this->isPhased()) {
            return (float) $this->amount;
        }

        $start = \Illuminate\Support\Carbon::parse($from)->startOfDay();
        $end = \Illuminate\Support\Carbon::parse($to)->startOfDay();
        $total = 0.0;

        for ($m = 1; $m <= 12; $m++) {
            $mStart = \Illuminate\Support\Carbon::create($year, $m, 1)->startOfDay();
            $mEnd = $mStart->copy()->endOfMonth()->startOfDay();
            $overlapStart = $start->greaterThan($mStart) ? $start : $mStart;
            $overlapEnd = $end->lessThan($mEnd) ? $end : $mEnd;

            if ($overlapStart->greaterThan($overlapEnd)) {
                continue;
            }

            $share = ($overlapStart->diffInDays($overlapEnd) + 1) / ($mStart->daysInMonth);
            $total += (float) $this->monthly_amounts[$m - 1] * $share;
        }

        return round($total, 2);
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
