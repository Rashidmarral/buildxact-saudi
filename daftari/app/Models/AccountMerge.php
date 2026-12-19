<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Account Merge & Retirement operation: either a merge of one or more
 * source accounts into a target (with the single reclass journal), or a plain
 * retirement of zero-balance accounts. Never deleted — a merge is undone only
 * by a compensating journal (AccountRetirementService::reverseMerge()).
 */
class AccountMerge extends Model
{
    use BelongsToCompany;

    public const OP_MERGE = 'merge';

    public const OP_RETIRE = 'retire';

    protected $fillable = [
        'company_id', 'operation', 'target_account_id', 'journal_entry_id', 'reversal_journal_entry_id',
        'merge_date', 'reason', 'status', 'repointed', 'created_by', 'reversed_by', 'reversed_at', 'reversal_reason',
    ];

    protected function casts(): array
    {
        return ['merge_date' => 'date', 'repointed' => 'array', 'reversed_at' => 'datetime'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(AccountMergeSource::class);
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'target_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isReversible(): bool
    {
        return $this->status === 'completed';
    }
}
