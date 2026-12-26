<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Illuminate\Support\Facades\Auth;

/** Every customer's retention that has been held back and not yet released. */
class RetentionRegisterController extends Controller
{
    public function __invoke()
    {
        $company = Auth::user()->company;

        $rows = Invoice::with('client')
            ->where('company_id', $company->id)
            ->where('retention_amount', '>', 0)
            ->whereIn('status', ['sent', 'partially_paid', 'overdue'])
            ->orderBy('issue_date')
            ->get()
            ->map(fn (Invoice $i) => [
                'invoice' => $i,
                'held' => $i->retentionOutstanding(),
                'held_base' => round($i->retentionOutstanding() * ((float) $i->exchange_rate ?: 1.0), 2),
                'days' => (int) $i->issue_date->diffInDays(now()),
            ])
            ->filter(fn ($r) => $r['held'] > 0)
            ->values();

        $byClient = $rows->groupBy(fn ($r) => $r['invoice']->client?->name ?? '—')
            ->map(fn ($group) => ['rows' => $group, 'total' => round($group->sum('held_base'), 2)])
            ->sortKeys();

        return view('user.reports.retention', [
            'byClient' => $byClient,
            'grandTotal' => round($rows->sum('held_base'), 2),
        ]);
    }
}
