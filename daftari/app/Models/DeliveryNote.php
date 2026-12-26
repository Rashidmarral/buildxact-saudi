<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryNote extends Model
{
    use BelongsToCompany;

    /** Routes by the document's own number, not the internal id — see Invoice::getRouteKeyName(). */
    public function getRouteKeyName(): string
    {
        return 'delivery_note_number';
    }

    protected $fillable = [
        'company_id', 'client_id', 'invoice_id', 'sales_order_id', 'branch_id', 'created_by',
        'delivery_note_number', 'status', 'issue_date',
        'driver_name', 'vehicle_number', 'received_by_name', 'notes', 'cancellation_reason', 'emailed_at', 'emailed_to',
    ];

    public function salesOrder(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'emailed_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DeliveryNoteItem::class)->orderBy('sort_order');
    }

    public function isIssued(): bool
    {
        return $this->status === 'issued';
    }
}
