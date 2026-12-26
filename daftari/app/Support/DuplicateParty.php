<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Warns before a second client or supplier is created for someone who is
 * already on file — same VAT number, same commercial registration, or the
 * same name. It never blocks for good: the form shows who matched, with
 * links, and a "save anyway" tick lets the user go ahead.
 */
class DuplicateParty
{
    /**
     * @param  class-string<Model>  $model  Client::class or Supplier::class
     * @return list<array{name:string,code:?string,reason:string,id:int}>
     */
    public static function matches(string $model, array $data, ?Model $ignore = null): array
    {
        $vat = trim((string) ($data['vat_number'] ?? ''));
        $cr = trim((string) ($data['cr_number'] ?? ''));
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) ($data['name'] ?? ''))));
        $nameAr = trim(preg_replace('/\s+/u', ' ', (string) ($data['name_ar'] ?? '')));

        if ($vat === '' && $cr === '' && $name === '' && $nameAr === '') {
            return [];
        }

        $query = $model::query()->when($ignore, fn ($q) => $q->whereKeyNot($ignore->getKey()))
            ->where(function ($q) use ($vat, $cr, $name, $nameAr) {
                if ($vat !== '') {
                    $q->orWhere('vat_number', $vat);
                }
                if ($cr !== '') {
                    $q->orWhere('cr_number', $cr);
                }
                if ($name !== '') {
                    $q->orWhereRaw('LOWER(TRIM(name)) = ?', [$name]);
                }
                if ($nameAr !== '') {
                    $q->orWhere('name_ar', $nameAr);
                }
            });

        $found = [];

        foreach ($query->limit(5)->get() as $row) {
            $reason = match (true) {
                $vat !== '' && $row->vat_number === $vat => __('same VAT number'),
                $cr !== '' && $row->cr_number === $cr => __('same commercial registration'),
                default => __('same name'),
            };

            $found[] = ['id' => $row->getKey(), 'name' => (string) $row->name, 'code' => $row->client_code ?? $row->supplier_code ?? null, 'reason' => $reason];
        }

        return $found;
    }

    /**
     * Matches the form should be stopped for, or [] when there are none,
     * the user ticked "save anyway", or an edit left the identifying
     * fields as they were (so an old duplicate doesn't nag on every edit).
     */
    public static function blockingMatches(Request $request, string $model, array $data, ?Model $existing = null): array
    {
        if ($request->boolean('confirm_duplicate')) {
            return [];
        }

        if ($existing) {
            $same = collect(['name', 'name_ar', 'vat_number', 'cr_number'])
                ->every(fn ($f) => (string) ($existing->{$f} ?? '') === (string) ($data[$f] ?? ''));

            if ($same) {
                return [];
            }
        }

        return self::matches($model, $data, $existing);
    }
}
