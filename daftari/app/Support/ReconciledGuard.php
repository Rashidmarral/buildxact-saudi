<?php

namespace App\Support;

use App\Models\BankStatementLine;
use Illuminate\Database\Eloquent\Model;

/**
 * A document matched to a line of a COMPLETED bank reconciliation has been
 * agreed with the bank statement. Voiding it, or changing what hits the bank,
 * would leave a reconciliation that still says "done" over books that no
 * longer agree with it — so those changes wait until the reconciliation is
 * reopened. A match in a reconciliation still in progress is simply released.
 */
class ReconciledGuard
{
    /** @param  array<int, int>  $ids */
    public static function error(string $type, array|int $ids): ?string
    {
        $line = BankStatementLine::where('matched_type', $type)
            ->whereIn('matched_id', (array) $ids)
            ->whereHas('reconciliation', fn ($q) => $q->where('status', 'completed'))
            ->with('reconciliation')
            ->first();

        if (! $line) {
            return null;
        }

        return __('This is matched on the bank reconciliation for statement date :date, which is already completed. Reopen that reconciliation first, then try again.', [
            'date' => $line->reconciliation->statement_date->format('Y-m-d'),
        ]);
    }

    /** Takes the document off any reconciliation still being worked on, so it no longer points at something void. */
    public static function release(string $type, array|int $ids): void
    {
        BankStatementLine::where('matched_type', $type)
            ->whereIn('matched_id', (array) $ids)
            ->whereHas('reconciliation', fn ($q) => $q->where('status', 'in_progress'))
            ->update(['matched_type' => null, 'matched_id' => null]);
    }

    /** Whether the submitted values differ from the saved ones for any of the given fields. */
    public static function changed(Model $model, array $data, array $fields): bool
    {
        foreach ($fields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $old = $model->{$field};
            $new = $data[$field];

            if ($old instanceof \DateTimeInterface) {
                if (substr((string) $new, 0, 10) !== $old->format('Y-m-d')) {
                    return true;
                }

                continue;
            }

            if (is_numeric($old) || is_numeric($new)) {
                if (abs((float) $old - (float) $new) > 0.004) {
                    return true;
                }

                continue;
            }

            if ((string) $old !== (string) $new) {
                return true;
            }
        }

        return false;
    }
}
