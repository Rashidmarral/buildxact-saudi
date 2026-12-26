<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Contract extends Model
{
    use BelongsToCompany;

    public const KINDS = ['customer', 'supplier', 'other'];

    protected $fillable = [
        'company_id', 'created_by', 'kind', 'client_id', 'supplier_id', 'counterparty_name', 'title', 'reference',
        'start_date', 'end_date', 'value', 'auto_renews', 'renewal_notice_days', 'status', 'notes', 'reminded_for_end_date',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', 'end_date' => 'date', 'reminded_for_end_date' => 'date',
            'value' => 'decimal:2', 'auto_renews' => 'boolean',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function counterpartyName(): string
    {
        return $this->client?->display_name ?? $this->supplier?->name ?? $this->counterparty_name ?? '—';
    }

    /** active (no end date, or ends later than the notice window), expiring, expired, or ended. */
    public function lifecycle(): string
    {
        if ($this->status === 'ended') {
            return 'ended';
        }

        if (! $this->end_date) {
            return 'active';
        }

        if ($this->end_date->lt(now()->startOfDay())) {
            return 'expired';
        }

        return $this->end_date->lte(now()->startOfDay()->addDays((int) $this->renewal_notice_days)) ? 'expiring' : 'active';
    }

    public function daysLeft(): ?int
    {
        return $this->end_date ? (int) now()->startOfDay()->diffInDays($this->end_date->copy()->startOfDay(), false) : null;
    }
}
