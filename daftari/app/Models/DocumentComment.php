<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A private, internal note on a document ("client promised payment
 * Thursday"). Never printed, emailed or shown to the client.
 */
class DocumentComment extends Model
{
    use BelongsToCompany;

    /** type key => [model class, permission needed to read/write notes on it] */
    public const TYPES = [
        'invoice' => [Invoice::class, 'invoices'],
        'quotation' => [Quotation::class, 'quotations'],
        'sales_order' => [SalesOrder::class, 'invoices'],
        'credit_note' => [CreditNote::class, 'invoices'],
        'bill' => [Bill::class, 'purchases'],
        'purchase_order' => [PurchaseOrder::class, 'purchases'],
    ];

    protected $fillable = ['company_id', 'commentable_type', 'commentable_id', 'user_id', 'body'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function keyFor(Model $model): ?string
    {
        foreach (self::TYPES as $key => [$class]) {
            if ($model instanceof $class) {
                return $key;
            }
        }

        return null;
    }

    /** @return \Illuminate\Support\Collection<int, self> oldest first */
    public static function forDocument(Model $model)
    {
        $key = self::keyFor($model);

        return $key ? self::with('user')->where('commentable_type', $key)->where('commentable_id', $model->getKey())->orderBy('id')->get() : collect();
    }
}
