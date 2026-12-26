<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class JournalEntry extends Model
{
    use BelongsToCompany;

    /** Routes by the document's own number, not the internal id — see Invoice::getRouteKeyName(). */
    public function getRouteKeyName(): string
    {
        return 'entry_number';
    }

    protected $fillable = [
        'company_id', 'entry_number', 'entry_date', 'source_type', 'source_id', 'description', 'created_by',
        'auto_reverse_on', 'auto_reversed_at',
    ];

    protected function casts(): array
    {
        return ['entry_date' => 'date', 'auto_reverse_on' => 'date', 'auto_reversed_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * "No attachments on Manual Journal Entries" — supporting evidence
     * (a bank fee notice, a correction memo, a backing calculation) for
     * ANY journal entry, manual or document-generated: the latter
     * already carries its own attachments via its source document
     * (Expense::attachments(), ...), but a note specific to the ledger
     * posting itself — not the document that caused it — had nowhere to
     * go before this.
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function totalDebit(): float
    {
        return (float) $this->lines->sum('debit');
    }

    public function totalCredit(): float
    {
        return (float) $this->lines->sum('credit');
    }

    /**
     * Where to send the user to actually fix this entry's underlying
     * document — editing or deleting a posted ledger entry directly would
     * destroy the audit trail, so a document-generated entry is corrected
     * by voiding or editing the document that created it instead (see
     * journals/show.blade.php). Only mapped for the source types a user
     * is realistically going to want to fix by hand; anything else —
     * cheque clearances, payroll, POS sales, VAT return netting, and
     * other batch/system-generated postings — has no single document to
     * send them to, so this returns null and the view falls back to a
     * plain explanation with no link.
     */
    public function sourceDocumentLink(): ?array
    {
        if (! $this->source_id) {
            return null;
        }

        $map = [
            'invoice' => ['model' => Invoice::class, 'route' => 'app.invoices.show', 'label' => __('Invoice')],
            'bill' => ['model' => Bill::class, 'route' => 'app.bills.show', 'label' => __('Bill')],
            'credit_note' => ['model' => CreditNote::class, 'route' => 'app.credit-notes.show', 'label' => __('Credit note')],
            'debit_note' => ['model' => DebitNote::class, 'route' => 'app.debit-notes.show', 'label' => __('Debit note')],
            // Expense/Income have no dedicated "show" page of their own —
            // editing is where a mistake actually gets fixed.
            'expense' => ['model' => Expense::class, 'route' => 'app.expenses.edit', 'label' => __('Expense')],
            'income' => ['model' => Income::class, 'route' => 'app.incomes.edit', 'label' => __('Income')],
            'receipt_voucher' => ['model' => ReceiptVoucher::class, 'route' => 'app.receipt-vouchers.show', 'label' => __('Receipt voucher')],
            'payment_voucher' => ['model' => PaymentVoucher::class, 'route' => 'app.payment-vouchers.show', 'label' => __('Payment voucher')],
            'bank_transfer' => ['model' => BankTransfer::class, 'route' => 'app.bank-transfers.show', 'label' => __('Bank transfer')],
            'contra_settlement' => ['model' => ContraSettlement::class, 'route' => 'app.contra-settlements.show', 'label' => __('Contra settlement')],
        ];

        $mapped = $map[$this->source_type] ?? null;

        if (! $mapped) {
            return null;
        }

        // Several of these models now route by their own document
        // number rather than this id (see Invoice::getRouteKeyName()),
        // so the actual model — not the raw source_id — has to be
        // passed to route() for it to build the right URL. A source
        // document deleted since this entry posted just drops the link
        // rather than pointing somewhere broken.
        $model = $mapped['model']::find($this->source_id);

        return $model ? ['url' => route($mapped['route'], $model), 'label' => $mapped['label']] : null;
    }
}
