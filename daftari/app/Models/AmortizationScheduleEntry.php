<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AmortizationScheduleEntry extends Model
{
    protected $fillable = ['amortization_schedule_id', 'period_no', 'period_date', 'amount', 'overflow_amount', 'journal_entry_id', 'posted_at'];

    protected function casts(): array
    {
        return ['period_date' => 'date', 'amount' => 'decimal:2', 'overflow_amount' => 'decimal:2', 'posted_at' => 'datetime'];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(AmortizationSchedule::class, 'amortization_schedule_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
