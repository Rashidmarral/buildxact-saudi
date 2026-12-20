<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A free-form label ("VIP", "Riyadh branch") a company can put on clients,
 * suppliers, items, invoices and bills, then filter those lists by.
 * Stored polymorphically in `taggables` by a short type key (never a class
 * name from user input).
 */
class Tag extends Model
{
    use BelongsToCompany;

    /** type key => [model class, permission to tag it] */
    public const TYPES = [
        'client' => [Client::class, 'clients'],
        'supplier' => [Supplier::class, 'suppliers'],
        'item' => [Item::class, 'items'],
        'invoice' => [Invoice::class, 'invoices'],
        'bill' => [Bill::class, 'purchases'],
    ];

    public const COLORS = ['slate', 'emerald', 'sky', 'amber', 'rose', 'violet'];

    protected $fillable = ['company_id', 'name', 'color'];

    public static function typeOf(Model $model): string
    {
        $key = array_search($model::class, array_column(self::TYPES, 0), true);
        abort_if($key === false, 404);

        return array_keys(self::TYPES)[$key];
    }

    /** Tags on one record, ordered by name. */
    public static function forRecord(Model $model)
    {
        return self::query()
            ->whereIn('id', DB::table('taggables')->where('taggable_type', self::typeOf($model))->where('taggable_id', $model->getKey())->pluck('tag_id'))
            ->orderByRaw('lower(name)')->get();
    }

    /**
     * Replace the record's tags with the given names (created on first
     * use). Names are trimmed, de-duplicated case-insensitively, capped at
     * 40 chars each and 15 per record.
     *
     * @param  array<int,string>  $names
     */
    public static function sync(Model $model, array $names): void
    {
        $clean = collect($names)->map(fn ($n) => mb_substr(trim((string) $n), 0, 40))
            ->filter()->unique(fn ($n) => mb_strtolower($n))->take(15)->values();

        $ids = $clean->map(function ($name) use ($model) {
            $existing = self::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();

            return ($existing ?? self::create(['company_id' => $model->company_id, 'name' => $name, 'color' => self::COLORS[abs(crc32(mb_strtolower($name))) % count(self::COLORS)]]))->id;
        });

        $type = self::typeOf($model);
        DB::table('taggables')->where('taggable_type', $type)->where('taggable_id', $model->getKey())->delete();
        foreach ($ids as $id) {
            DB::table('taggables')->insert(['tag_id' => $id, 'taggable_type' => $type, 'taggable_id' => $model->getKey()]);
        }
    }

    /**
     * Ids of the records of one type carrying a tag, as a subquery — for
     * reports that filter by a client's or supplier's tag. Only a tag of
     * this company counts; an unknown or foreign tag id matches nothing
     * rather than being ignored, so a report never silently widens.
     */
    public static function recordIds($tagId, string $type): \Illuminate\Database\Query\Builder
    {
        $own = self::query()->whereKey((int) $tagId)->exists();

        return DB::table('taggables')->where('taggable_type', $type)
            ->where('tag_id', $own ? (int) $tagId : 0)->select('taggable_id');
    }

    /** Tags actually used on one type of record, for a report's filter list. */
    public static function usedOn(string $type)
    {
        return self::query()
            ->whereIn('id', DB::table('taggables')->where('taggable_type', $type)->select('tag_id'))
            ->orderByRaw('lower(name)')->get(['id', 'name']);
    }

    /** Restrict a list query to records carrying the given tag id. */
    public static function filter(Builder $query, $tagId, string $type): Builder
    {
        if (! $tagId) {
            return $query;
        }

        $table = $query->getModel()->getTable();

        return $query->whereIn($table.'.id', DB::table('taggables')->where('tag_id', (int) $tagId)->where('taggable_type', $type)->select('taggable_id'));
    }
}
