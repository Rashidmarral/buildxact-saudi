<?php

namespace App\Services\Reports;

use App\Models\Bill;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Invoice;
use App\Models\PaymentVoucher;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\ReceiptVoucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Finds holes in each document's numbering. Numbers look like
 * "INV-2026-00005" or "PV-00012": everything before the trailing digits
 * is the series, the digits are the sequence. A missing number is one
 * that was handed out (somewhere between the lowest and highest number
 * of its series) but no longer exists as a document — which is exactly
 * what an auditor or ZATCA reviewer asks about. A document that was
 * cancelled or voided still has its number, so it is NOT a gap.
 */
class NumberGapService
{
    /** @return array<string, array{0: class-string<Model>, 1: string}> type => [model, number column] */
    public static function types(): array
    {
        return [
            'invoices' => [Invoice::class, 'invoice_number'],
            'credit_notes' => [CreditNote::class, 'credit_note_number'],
            'debit_notes' => [DebitNote::class, 'debit_note_number'],
            'bills' => [Bill::class, 'bill_number'],
            'payment_vouchers' => [PaymentVoucher::class, 'voucher_number'],
            'receipt_vouchers' => [ReceiptVoucher::class, 'voucher_number'],
            'quotations' => [Quotation::class, 'quotation_number'],
            'purchase_orders' => [PurchaseOrder::class, 'po_number'],
        ];
    }

    /**
     * @return list<array{series: string, from: string, to: string, count: int, missing: list<string>, deleted: list<string>}>
     */
    public function forType(Company $company, string $type): array
    {
        [$model, $column] = self::types()[$type] ?? abort(404);

        $query = $model::withoutGlobalScopes()->where('company_id', $company->id);
        if (in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($model), true)) {
            $query->withTrashed();
        }

        $rows = $query->get([$column, ...(in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($model), true) ? ['deleted_at'] : [])]);

        $series = [];
        foreach ($rows as $row) {
            $number = (string) $row->{$column};
            if (! preg_match('/^(.*?)(\d+)$/', $number, $m)) {
                continue;
            }
            $series[$m[1]][(int) $m[2]] = [
                'width' => strlen($m[2]),
                'deleted' => $row->deleted_at ?? null,
            ];
        }

        $out = [];
        ksort($series);
        foreach ($series as $prefix => $numbers) {
            ksort($numbers);
            $keys = array_keys($numbers);
            $min = $keys[0];
            $max = end($keys);
            $width = max(array_column($numbers, 'width'));

            $missing = [];
            $deleted = [];
            for ($i = $min; $i <= $max; $i++) {
                if (! isset($numbers[$i])) {
                    $missing[] = $prefix.str_pad((string) $i, $width, '0', STR_PAD_LEFT);
                } elseif ($numbers[$i]['deleted']) {
                    $deleted[] = $prefix.str_pad((string) $i, $width, '0', STR_PAD_LEFT);
                }
            }

            $out[] = [
                'series' => $prefix === '' ? '—' : rtrim($prefix, '-'),
                'from' => $prefix.str_pad((string) $min, $width, '0', STR_PAD_LEFT),
                'to' => $prefix.str_pad((string) $max, $width, '0', STR_PAD_LEFT),
                'count' => count($numbers),
                'missing' => $missing,
                'deleted' => $deleted,
            ];
        }

        return $out;
    }

    /** @return array<string, int> type => number of gaps found */
    public function summary(Company $company): array
    {
        $summary = [];
        foreach (array_keys(self::types()) as $type) {
            $summary[$type] = collect($this->forType($company, $type))->sum(fn ($s) => count($s['missing']) + count($s['deleted']));
        }

        return $summary;
    }
}
