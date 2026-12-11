<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named set of item prices (wholesale, VIP, ...) assigned to clients.
 * It only supplies the default unit price when an item is picked on a
 * sales document for that client — the line price can still be edited.
 */
class PriceList extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'notes', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PriceListItem::class);
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    /**
     * [clientId => [itemId => price]] for every client on an active list —
     * what the invoice/quotation forms use to default a line's price.
     */
    public static function clientPriceMap(): array
    {
        if (! auth()->user()?->company?->price_lists_enabled) {
            return [];
        }

        $lists = static::where('is_active', true)->with('prices')->get()->keyBy('id');
        $map = [];

        foreach (Client::whereIn('price_list_id', $lists->keys())->get(['id', 'price_list_id']) as $client) {
            $map[$client->id] = $lists[$client->price_list_id]->prices->mapWithKeys(fn ($p) => [$p->item_id => (float) $p->price])->all();
        }

        return $map;
    }
}
