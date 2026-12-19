<?php

namespace App\Services\Purchases;

use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use Illuminate\Support\Carbon;

/**
 * Lines up a supplier's own statement against what the books say we owe
 * them. Nothing is saved or posted: it is a worksheet that shows what
 * matches and what does not, so the accounts-payable clerk knows whether
 * to record a missing bill, chase a payment, or query a wrong amount.
 *
 * Amounts are "what we owe": positive raises the balance (a bill), negative
 * lowers it (a payment). The supplier's statement is read from their side,
 * so their debit column (they billed us) is positive and their credit
 * column (we paid / they credited us) is negative.
 */
class SupplierReconciliationService
{
    private const DATE_TOLERANCE_DAYS = 7;

    /**
     * @param  list<array<string,string>>  $rows  CSV rows keyed date, reference, description, debit, credit (or amount)
     * @return array<string, mixed>
     */
    public function reconcile(Supplier $supplier, array $rows, ?Carbon $from = null, ?Carbon $to = null, ?float $theirClosing = null): array
    {
        [$theirs, $errors] = $this->parseTheirLines($rows);

        $dates = array_map(fn ($l) => $l['date'], $theirs);
        $from ??= $dates ? Carbon::parse(min($dates))->startOfDay() : now()->startOfYear();
        $to ??= $dates ? Carbon::parse(max($dates))->endOfDay() : now()->endOfDay();

        $theirs = array_values(array_filter($theirs, fn ($l) => Carbon::parse($l['date'])->betweenIncluded($from->copy()->startOfDay(), $to->copy()->endOfDay())));

        $ours = $this->ourEntries($supplier);
        $opening = round(array_sum(array_map(fn ($e) => $e['amount'], array_filter($ours, fn ($e) => $e['date']->lt($from->copy()->startOfDay())))), 2);
        $oursInRange = array_values(array_filter($ours, fn ($e) => $e['date']->betweenIncluded($from->copy()->startOfDay(), $to->copy()->endOfDay())));
        $closing = round($opening + array_sum(array_map(fn ($e) => $e['amount'], $oursInRange)), 2);

        $matched = [];
        $differences = [];
        $theirOpen = $theirs;
        $oursOpen = $oursInRange;

        // Pass 1: same reference and same amount. Pass 2: same amount, dates close together.
        foreach ([1, 2] as $pass) {
            foreach ($theirOpen as $ti => $t) {
                $best = null;
                $bestDistance = PHP_INT_MAX;
                foreach ($oursOpen as $oi => $o) {
                    if (abs($t['amount'] - $o['amount']) > 0.005) {
                        continue;
                    }
                    $days = (int) abs(Carbon::parse($t['date'])->diffInDays($o['date']));
                    if ($pass === 1 && ! $this->referencesMatch($t['reference'], $o['refs'])) {
                        continue;
                    }
                    if ($pass === 2 && $days > self::DATE_TOLERANCE_DAYS) {
                        continue;
                    }
                    if ($days < $bestDistance) {
                        $best = $oi;
                        $bestDistance = $days;
                    }
                }
                if ($best !== null) {
                    $matched[] = ['theirs' => $t, 'ours' => $oursOpen[$best], 'by' => $pass === 1 ? 'reference' : 'date'];
                    unset($theirOpen[$ti], $oursOpen[$best]);
                }
            }
        }

        // Pass 3: the same document on both sides but the amounts disagree.
        foreach ($theirOpen as $ti => $t) {
            foreach ($oursOpen as $oi => $o) {
                if ($this->referencesMatch($t['reference'], $o['refs']) && ($t['amount'] > 0) === ($o['amount'] > 0)) {
                    $differences[] = ['theirs' => $t, 'ours' => $o, 'difference' => round($t['amount'] - $o['amount'], 2)];
                    unset($theirOpen[$ti], $oursOpen[$oi]);
                    break;
                }
            }
        }

        $theirOnly = array_values($theirOpen);
        $oursOnly = array_values($oursOpen);

        $theirNet = round(array_sum(array_column($theirs, 'amount')), 2);
        $oursNet = round(array_sum(array_column($oursInRange, 'amount')), 2);
        $sum = fn (array $list) => round(array_sum(array_column($list, 'amount')), 2);

        return [
            'from' => $from,
            'to' => $to,
            'errors' => $errors,
            'matched' => $matched,
            'differences' => $differences,
            'their_only' => $theirOnly,
            'ours_only' => $oursOnly,
            'their_net' => $theirNet,
            'ours_net' => $oursNet,
            'net_difference' => round($theirNet - $oursNet, 2),
            // Every riyal of difference is explained by one of these three lists.
            'explained' => round(array_sum(array_column($differences, 'difference')) + $sum($theirOnly) - $sum($oursOnly), 2),
            'ours_opening' => $opening,
            'ours_closing' => $closing,
            'their_closing' => $theirClosing,
            'closing_difference' => $theirClosing === null ? null : round($theirClosing - $closing, 2),
        ];
    }

    /** @return array{0: list<array{date: string, reference: string, description: string, amount: float}>, 1: list<string>} */
    private function parseTheirLines(array $rows): array
    {
        $lines = [];
        $errors = [];

        foreach ($rows as $i => $row) {
            $n = $i + 2;
            $date = $this->parseDate($row['date'] ?? '');
            if (! $date) {
                $errors[] = __('Row :n: skipped — the date ":v" is not valid.', ['n' => $n, 'v' => $row['date'] ?? '']);

                continue;
            }

            if (isset($row['amount']) && $row['amount'] !== '') {
                $amount = $this->number($row['amount']);
            } else {
                $amount = $this->number($row['debit'] ?? '') - $this->number($row['credit'] ?? '');
            }

            if (abs($amount) < 0.005) {
                $errors[] = __('Row :n: skipped — no amount.', ['n' => $n]);

                continue;
            }

            $lines[] = [
                'date' => $date->toDateString(),
                'reference' => trim((string) ($row['reference'] ?? $row['document'] ?? '')),
                'description' => trim((string) ($row['description'] ?? '')),
                'amount' => round($amount, 2),
            ];
        }

        return [$lines, $errors];
    }

    /** @return list<array{date: Carbon, refs: list<string>, label: string, amount: float, kind: string}> */
    private function ourEntries(Supplier $supplier): array
    {
        $company = $supplier->company;
        $entries = [];

        $bills = Bill::withoutGlobalScopes()->where('supplier_id', $supplier->id)->whereNotIn('status', ['draft', 'void'])->where('currency', $company->currency)->get();
        foreach ($bills as $bill) {
            $entries[] = ['date' => $bill->bill_date->copy()->startOfDay(), 'refs' => array_filter([$bill->bill_number, $bill->supplier_reference]), 'label' => __('Bill :n', ['n' => $bill->bill_number]), 'amount' => round((float) $bill->total, 2), 'kind' => 'bill'];
        }

        foreach (BillPayment::whereIn('bill_id', $bills->pluck('id'))->with('bill')->get() as $payment) {
            $entries[] = ['date' => $payment->paid_at->copy()->startOfDay(), 'refs' => array_filter([$payment->reference, $payment->bill?->bill_number]), 'label' => __('Payment :n', ['n' => $payment->reference ?: ($payment->bill?->bill_number ?? '')]), 'amount' => -round((float) $payment->amount, 2), 'kind' => 'payment'];
        }

        foreach (ReceiptVoucher::withoutGlobalScopes()->where('supplier_id', $supplier->id)->where('is_supplier_refund', true)->where('status', 'issued')->get() as $voucher) {
            $entries[] = ['date' => $voucher->date->copy()->startOfDay(), 'refs' => array_filter([$voucher->voucher_number, $voucher->reference ?? null]), 'label' => __('Refund received :n', ['n' => $voucher->voucher_number]), 'amount' => round((float) $voucher->amount, 2), 'kind' => 'refund'];
        }

        foreach (PaymentVoucher::withoutGlobalScopes()->where('supplier_id', $supplier->id)->where('is_supplier_advance', true)->where('status', 'issued')->withSum('billPaymentAllocations as allocated_amount', 'amount')->get() as $voucher) {
            $open = round((float) $voucher->amount - (float) ($voucher->allocated_amount ?? 0), 2);
            if ($open > 0.004) {
                $entries[] = ['date' => $voucher->date->copy()->startOfDay(), 'refs' => array_filter([$voucher->voucher_number, $voucher->reference ?? null]), 'label' => __('Advance paid :n', ['n' => $voucher->voucher_number]), 'amount' => -$open, 'kind' => 'advance'];
            }
        }

        usort($entries, fn ($a, $b) => $a['date'] <=> $b['date']);

        return array_values($entries);
    }

    private function referencesMatch(string $theirs, array $oursList): bool
    {
        $a = $this->normalise($theirs);
        if (strlen($a) < 3) {
            return false;
        }
        foreach ($oursList as $ours) {
            $b = $this->normalise((string) $ours);
            if (strlen($b) >= 3 && ($a === $b || str_contains($a, $b) || str_contains($b, $a))) {
                return true;
            }
        }

        return false;
    }

    private function normalise(string $value): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value) ?? '');
    }

    private function number(?string $value): float
    {
        $value = trim((string) $value);
        if ($value === '') {
            return 0.0;
        }
        $negative = str_starts_with($value, '(') && str_ends_with($value, ')');
        $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $value)) ?? '';

        $number = (float) $clean;

        return $negative ? -abs($number) : $number;
    }

    private function parseDate(string $value): ?Carbon
    {
        $value = trim($value);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (\Throwable) {
                continue;
            }
            if ($date !== false && $date->format($format) === $value) {
                return $date;
            }
        }

        return null;
    }
}
