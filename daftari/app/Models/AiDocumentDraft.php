<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiDocumentDraft extends Model
{
    use BelongsToCompany;

    public const CLASSIFICATIONS = ['expense', 'bill', 'manual_journal'];

    protected $fillable = [
        'company_id', 'file_path', 'file_original_name', 'file_mime_type', 'file_size',
        'classification', 'confidence', 'reasoning',
        'vendor_name', 'document_date', 'document_number', 'subtotal', 'vat_amount', 'total_amount',
        'lines', 'raw_ai_response', 'status', 'ai_error',
        'journal_entry_id', 'created_by', 'approved_by', 'approved_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'document_date' => 'date',
            'lines' => 'array',
            'raw_ai_response' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function totalDebit(): float
    {
        return round(array_sum(array_map(fn ($line) => (float) ($line['debit'] ?? 0), $this->lines ?? [])), 2);
    }
}
