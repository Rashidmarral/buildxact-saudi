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

    /** Page a notification should open for the document (null if it has no show route). */
    public static function urlFor(string $type, Model $doc): ?string
    {
        $route = match ($type) {
            'invoice' => 'app.invoices.show',
            'quotation' => 'app.quotations.show',
            'sales_order' => 'app.sales-orders.show',
            'credit_note' => 'app.credit-notes.show',
            'bill' => 'app.bills.show',
            'purchase_order' => 'app.purchase-orders.show',
            default => null,
        };

        return $route && \Illuminate\Support\Facades\Route::has($route) ? route($route, $doc) : null;
    }

    /** Teammates who can see this kind of document (and so can be @mentioned on it). */
    public static function mentionable(string $type, int $companyId)
    {
        $permission = self::TYPES[$type][1] ?? null;

        return User::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('name')->get()
            ->filter(fn (User $u) => $permission && $u->hasPermission($permission))->values();
    }

    /** Teammates named as "@Full Name" in a note body (case-insensitive; longest names win so "Sara Ali" beats "Sara"). */
    public static function mentionedIn(string $body, string $type, int $companyId)
    {
        $found = collect();
        $remaining = $body;

        foreach (self::mentionable($type, $companyId)->sortByDesc(fn (User $u) => mb_strlen($u->name)) as $user) {
            $needle = '@'.$user->name;
            $pos = mb_stripos($remaining, $needle);

            if ($pos === false) {
                continue;
            }

            // Whole-name match only: "@Sara" must not fire on "@Sarah".
            $after = mb_substr($remaining, $pos + mb_strlen($needle), 1);
            if ($after !== '' && preg_match('/[\p{L}\p{N}]/u', $after)) {
                continue;
            }

            $found->push($user);
            $remaining = mb_substr($remaining, 0, $pos).str_repeat(' ', mb_strlen($needle)).mb_substr($remaining, $pos + mb_strlen($needle));
        }

        return $found;
    }
}
