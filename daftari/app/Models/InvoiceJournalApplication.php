<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of a manual-journal credit on a customer's account to settle (part of) an
 * invoice — see this table's migration. The InvoicePayment is what the invoice reads;
 * this row is the link back to the journal line so the same credit cannot be used twice
 * and the entry cannot be reversed while an invoice relies on it.
 */
class InvoiceJournalApplication extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'invoice_id', 'invoice_payment_id', 'journal_entry_line_id', 'created_by', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function invoicePayment(): BelongsTo
    {
        return $this->belongsTo(InvoicePayment::class);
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
