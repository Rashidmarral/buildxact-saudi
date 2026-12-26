<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A private payment log kept by the platform owner (Super Admin) for their own
 * Kafeel (sponsor) — license/Iqama fees, insurance, fines, cash handed to the
 * sponsor's staff, subscriptions and so on. It belongs to no company, is never
 * posted to the GL, and is not reachable from any company account.
 */
class KafeelPayment extends Model
{
    use SoftDeletes;

    /**
     * Personal to the platform owner: only rows that belong to no company are
     * ever visible. A company user can never reach one, and no company is
     * able to switch the feature on.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('platform_owned', fn (Builder $q) => $q->whereNull($q->getModel()->getTable().'.company_id'));
    }

    public const CATEGORIES = [
        'license_fee' => 'License / Iqama fee',
        'insurance' => 'Health insurance',
        'maintenance' => 'Vehicle / equipment maintenance',
        'fine' => 'Fine',
        'cash_transfer' => 'Cash transfer',
        'fuel' => 'Fuel',
        'subscription' => 'Subscription',
        'recharge' => 'Mobile / data recharge',
        'grocery' => 'Grocery',
        'utility' => 'Utility',
        'other' => 'Other',
    ];

    protected $fillable = [
        'payment_date', 'paid_to', 'category', 'description', 'amount', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function categoryLabel(): string
    {
        return __(self::CATEGORIES[$this->category] ?? self::CATEGORIES['other']);
    }
}
