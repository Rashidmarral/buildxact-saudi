<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of a manual-journal debit on a supplier's account to settle (part of)
 * a bill — see this table's migration. The BillPayment is what the bill reads;
 * this row is the link back to the journal line so the same debit cannot be
 * used twice and the entry cannot be reversed while a bill relies on it.
 */
class BillJournalApplication extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'bill_id', 'bill_payment_id', 'journal_entry_line_id', 'created_by', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function billPayment(): BelongsTo
    {
        return $this->belongsTo(BillPayment::class);
    }

    public function journalEntryLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
