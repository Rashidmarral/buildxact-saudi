<?php

namespace App\Services\Admin;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Expense;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\ReceiptVoucher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * "we have record the old months records to our daftri app so old data
 * get receipt, payment voucher newer same for journal entries as well,
 * purchases etc ... if the date is old get number 1 then on second date
 * data should number get 2" — importing historical records out of
 * creation order leaves each document's own number reflecting the order
 * it was TYPED IN, not the order its real-world date falls in. This
 * resequences a company's numbers for one or more document categories so
 * number 1 is always the earliest dated document, number 2 the next, and
 * so on, preserving each category's own prefix/padding format.
 *
 * Deliberately excludes Invoices, Credit Notes, and Debit Notes — every
 * one of those can already be reported to ZATCA (see
 * Company::hasAnyZatcaActivity() and the Zatca*Log models), and its
 * invoice_number is baked into that signed submission. Renumbering one
 * after the fact would create a permanent mismatch against what's on
 * file with the tax authority with no way to undo it; there is no
 * "unsent" carve-out here because a document can be amended and resent
 * later even if it looks untouched today. Journal Entries are safe to
 * include even when their source_type is 'bill'/'fixed_asset'/etc. —
 * entry_number is this app's own internal ledger reference, never
 * reported anywhere outside it, regardless of what created the posting.
 */
class DocumentRenumberingService
{
    /**
     * One entry per renumberable category. 'date_column' is what the
     * date order is taken from; ties on the same date keep their current
     * relative order (stable sort) rather than reordering arbitrarily.
     * 'with_trashed' categories (Receipt/Payment Vouchers use
     * SoftDeletes) must still be included and renumbered along with
     * everything else — a soft-deleted row's old number still occupies
     * the company's unique (company_id, number) index, so leaving it
     * out risks a newly-assigned number colliding with it.
     *
     * @return array<string, array{label: string, model: class-string, number_column: string, date_column: string, prefix_column: string, counter_column: string, pad: int, with_trashed: bool}>
     */
    public static function registry(): array
    {
        return [
            'journal_entries' => [
                'label' => __('Journal Entries (General Ledger)'),
                'model' => JournalEntry::class, 'number_column' => 'entry_number', 'date_column' => 'entry_date',
                'prefix_column' => 'journal_prefix', 'counter_column' => 'next_journal_number', 'pad' => 5, 'with_trashed' => false,
            ],
            'receipt_vouchers' => [
                'label' => __('Receipt Vouchers'),
                'model' => ReceiptVoucher::class, 'number_column' => 'voucher_number', 'date_column' => 'date',
                'prefix_column' => 'receipt_prefix', 'counter_column' => 'next_receipt_number', 'pad' => 5, 'with_trashed' => true,
            ],
            'payment_vouchers' => [
                'label' => __('Payment Vouchers'),
                'model' => PaymentVoucher::class, 'number_column' => 'voucher_number', 'date_column' => 'date',
                'prefix_column' => 'payment_voucher_prefix', 'counter_column' => 'next_payment_voucher_number', 'pad' => 5, 'with_trashed' => true,
            ],
            'bills' => [
                'label' => __('Bills'),
                'model' => Bill::class, 'number_column' => 'bill_number', 'date_column' => 'bill_date',
                'prefix_column' => 'bill_prefix', 'counter_column' => 'next_bill_number', 'pad' => 5, 'with_trashed' => false,
            ],
            'purchase_orders' => [
                'label' => __('Purchase Orders'),
                'model' => PurchaseOrder::class, 'number_column' => 'po_number', 'date_column' => 'order_date',
                'prefix_column' => 'po_prefix', 'counter_column' => 'next_po_number', 'pad' => 5, 'with_trashed' => false,
            ],
            'purchase_returns' => [
                'label' => __('Purchase Returns'),
                'model' => PurchaseReturn::class, 'number_column' => 'return_number', 'date_column' => 'issue_date',
                'prefix_column' => 'purchase_return_prefix', 'counter_column' => 'next_purchase_return_number', 'pad' => 5, 'with_trashed' => false,
            ],
            'fixed_assets' => [
                'label' => __('Fixed Assets'),
                'model' => FixedAsset::class, 'number_column' => 'asset_code', 'date_column' => 'acquisition_date',
                'prefix_column' => 'asset_prefix', 'counter_column' => 'next_asset_number', 'pad' => 6, 'with_trashed' => false,
            ],
            'expenses' => [
                'label' => __('Expenses'),
                'model' => Expense::class, 'number_column' => 'expense_number', 'date_column' => 'expense_date',
                'prefix_column' => 'expense_prefix', 'counter_column' => 'next_expense_number', 'pad' => 5, 'with_trashed' => true,
            ],
        ];
    }

    /**
     * Every row for this company and category, in the order a correct
     * renumber would assign them, each carrying its current number
     * alongside what it would become — read-only, safe to call freely
     * for a confirmation screen before anything is written.
     *
     * @return array{label: string, rows: Collection, out_of_order: int}
     */
    public function preview(Company $company, string $key): array
    {
        $category = self::registry()[$key] ?? throw new \InvalidArgumentException("Unknown renumbering category [{$key}].");

        $rows = $this->orderedRows($company, $category);
        $prefix = $company->{$category['prefix_column']};
        $outOfOrder = 0;

        $rows = $rows->values()->map(function ($row, int $index) use ($category, $prefix, &$outOfOrder) {
            $newNumber = $prefix.'-'.str_pad((string) ($index + 1), $category['pad'], '0', STR_PAD_LEFT);
            $changed = $row->{$category['number_column']} !== $newNumber;
            $outOfOrder += $changed ? 1 : 0;

            return [
                'id' => $row->id,
                'date' => $row->{$category['date_column']},
                'old_number' => $row->{$category['number_column']},
                'new_number' => $newNumber,
                'changed' => $changed,
            ];
        });

        return ['label' => $category['label'], 'rows' => $rows, 'out_of_order' => $outOfOrder];
    }

    /**
     * Applies the renumbering for every selected category, all inside one
     * transaction. Each category is written in two passes — every row
     * first to a collision-proof placeholder, then to its real new
     * number — because a straight one-pass update can ask the database
     * to give row A number 1 while row B (not yet updated) still holds
     * number 1 itself, tripping the very (company_id, number) unique
     * index this is careful to never violate. The company's own counter
     * for that category is left pointing just past the highest number
     * now in use, so the next document created continues the sequence
     * rather than colliding with it.
     *
     * @param  array<int, string>  $categoryKeys
     * @return array<string, int> changed-row count per category actually touched
     */
    public function execute(Company $company, array $categoryKeys): array
    {
        $registry = self::registry();
        $categoryKeys = array_values(array_intersect($categoryKeys, array_keys($registry)));

        if ($categoryKeys === []) {
            return [];
        }

        return DB::transaction(function () use ($company, $registry, $categoryKeys) {
            $changed = [];

            foreach ($categoryKeys as $key) {
                $category = $registry[$key];
                $preview = $this->preview($company, $key);
                $rows = $preview['rows']->filter(fn (array $row) => $row['changed'])->values();

                if ($rows->isEmpty()) {
                    $changed[$key] = 0;

                    continue;
                }

                $model = $category['model'];
                $numberColumn = $category['number_column'];
                // A soft-deleted row (with_trashed categories) must be
                // reachable by these updates too — $model::query() alone
                // silently excludes it via SoftDeletingScope, leaving its
                // old number in place to collide with whatever this loop
                // assigns next.
                $baseQuery = fn () => $category['with_trashed'] ? $model::withTrashed() : $model::query();

                foreach ($rows as $row) {
                    $baseQuery()->whereKey($row['id'])->update([$numberColumn => 'TMP-RENUMBER-'.$row['id']]);
                }

                foreach ($rows as $row) {
                    $baseQuery()->whereKey($row['id'])->update([$numberColumn => $row['new_number']]);
                }

                $changed[$key] = $rows->count();

                $totalForCategory = $preview['rows']->count();
                Company::withoutGlobalScopes()->whereKey($company->id)->update([
                    $category['counter_column'] => $totalForCategory + 1,
                ]);
            }

            return $changed;
        });
    }

    private function orderedRows(Company $company, array $category): Collection
    {
        /** @var class-string<Model> $model */
        $model = $category['model'];

        $query = $category['with_trashed']
            ? $model::withTrashed()
            : $model::query();

        return $query->where('company_id', $company->id)
            ->orderBy($category['date_column'])
            ->orderBy('id')
            ->get();
    }
}
