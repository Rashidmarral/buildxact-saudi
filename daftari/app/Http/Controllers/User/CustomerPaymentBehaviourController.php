<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * How each customer actually pays: average days from invoice to final payment,
 * how often (and by how much) they pay after the due date, and what is overdue
 * right now. A fully paid invoice counts from its issue date to its last payment.
 * Draft, cancelled and imported invoices are left out (imported history carries
 * the import date, not the real payment date).
 */
class CustomerPaymentBehaviourController extends Controller
{
    public const WINDOWS = [3, 6, 12, 24];

    public function __invoke(Request $request)
    {
        $months = in_array((int) $request->query('months'), self::WINDOWS, true) ? (int) $request->query('months') : 12;
        $since = now()->subMonths($months)->startOfDay();
        $currency = Auth::user()->company->currency;

        $stats = [];
        Invoice::with(['client', 'invoicePayments'])
            ->whereNotIn('status', ['draft', 'cancelled', 'pending_approval'])->where('is_imported', false)
            ->where('currency', $currency)->whereDate('issue_date', '>=', $since)->whereHas('client')
            ->get()->each(function (Invoice $i) use (&$stats) {
                $s = &$stats[$i->client_id];
                $s ??= ['client' => $i->client, 'billed' => 0.0, 'invoices' => 0, 'paid' => 0, 'days_total' => 0, 'late' => 0, 'late_days_total' => 0, 'overdue' => 0.0];
                $s['invoices']++;
                $s['billed'] += (float) $i->total;

                $balance = $i->balanceDue();
                if ($balance <= 0.004 && $i->invoicePayments->isNotEmpty()) {
                    $paidAt = $i->invoicePayments->max('paid_at');
                    $s['paid']++;
                    $s['days_total'] += max(0, (int) $i->issue_date->startOfDay()->diffInDays($paidAt->startOfDay(), false));
                    $due = $i->due_date ?? $i->issue_date;
                    if ($paidAt->startOfDay()->gt($due->startOfDay())) {
                        $s['late']++;
                        $s['late_days_total'] += (int) $due->startOfDay()->diffInDays($paidAt->startOfDay());
                    }
                } elseif ($balance > 0.004 && ($i->due_date ?? $i->issue_date)->startOfDay()->lt(now()->startOfDay())) {
                    $s['overdue'] += $balance;
                }
            });

        $rows = collect($stats)->map(fn (array $s) => $s + [
            'avg_days' => $s['paid'] ? round($s['days_total'] / $s['paid'], 1) : null,
            'late_pct' => $s['paid'] ? (int) round($s['late'] / $s['paid'] * 100) : null,
            'avg_late_days' => $s['late'] ? round($s['late_days_total'] / $s['late'], 1) : null,
        ])->sortByDesc(fn ($r) => [$r['avg_days'] ?? -1, $r['overdue']])->values();

        $paidTotal = $rows->sum('paid');

        return view('user.reports.customer-payment-behaviour', [
            'rows' => $rows, 'months' => $months, 'windows' => self::WINDOWS,
            'overallAvg' => $paidTotal ? round($rows->sum('days_total') / $paidTotal, 1) : null,
            'overallLatePct' => $paidTotal ? round($rows->sum('late') / $paidTotal * 100) : null,
            'overdueTotal' => $rows->sum('overdue'),
        ]);
    }
}
