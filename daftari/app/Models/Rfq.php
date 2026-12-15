<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request for quotation: one list of wanted items sent to several suppliers,
 * their quoted prices recorded side by side, then one supplier awarded and a
 * purchase order started from their prices. It posts nothing to the ledger.
 */
class Rfq extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['draft', 'sent', 'awarded', 'cancelled'];

    protected $fillable = [
        'company_id', 'rfq_number', 'title', 'purchase_requisition_id', 'project_id', 'needed_by_date', 'response_deadline',
        'status', 'notes', 'sent_at', 'awarded_supplier_id', 'purchase_order_id', 'created_by',
    ];

    protected function casts(): array
    {
        return ['needed_by_date' => 'date', 'response_deadline' => 'date', 'sent_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(RfqItem::class)->orderBy('sort_order');
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(RfqSupplier::class);
    }

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'purchase_requisition_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function awardedSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'awarded_supplier_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * The comparison: for each invited supplier, a price per RFQ line and a
     * total. A supplier's total is only meaningful (and only eligible for
     * "lowest") when it quoted every line.
     *
     * @return array{rows: array<int, array>, lowest_supplier_id: int|null, lowest_line: array<int,int>}
     */
    public function comparison(): array
    {
        $this->loadMissing('items', 'invitations.supplier', 'invitations.quoteLines');

        $rows = [];
        $lowestLine = [];

        foreach ($this->invitations as $invite) {
            $prices = $invite->quoteLines->pluck('unit_price', 'rfq_item_id');
            $total = 0.0;
            $complete = $invite->status === 'quoted' && $this->items->isNotEmpty();

            foreach ($this->items as $line) {
                if (! $prices->has($line->id)) {
                    $complete = false;

                    continue;
                }
                $total += (float) $prices[$line->id] * (float) $line->quantity;
            }

            $rows[$invite->id] = ['invite' => $invite, 'prices' => $prices, 'total' => round($total, 2), 'complete' => $complete];
        }

        foreach ($this->items as $line) {
            $best = null;
            foreach ($rows as $inviteId => $row) {
                if ($row['prices']->has($line->id) && ($best === null || (float) $row['prices'][$line->id] < (float) $rows[$best]['prices'][$line->id])) {
                    $best = $inviteId;
                }
            }
            if ($best !== null) {
                $lowestLine[$line->id] = $best;
            }
        }

        $lowest = collect($rows)->where('complete', true)->sortBy('total')->keys()->first();

        return ['rows' => $rows, 'lowest_invite_id' => $lowest, 'lowest_line' => $lowestLine];
    }
}
