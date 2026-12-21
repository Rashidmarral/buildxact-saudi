<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\Item;
use App\Models\LoyaltyCardTransaction;
use App\Models\MachineryAsset;
use App\Models\PayrollRun;
use App\Models\PosSale;
use App\Models\Project;
use App\Models\Quotation;
use App\Models\RepairJob;
use App\Models\RestaurantOrder;
use App\Models\VatReturnPeriod;
use App\Models\ZatcaInvoiceLog;
use App\Services\Features\FeatureAccessService;
use App\Services\Reports\FinancialReportService;
use App\Support\VatPeriods;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    use \App\Http\Controllers\User\Concerns\ResolvesReportPeriod;

    /** The periods the headline figures can be switched between. */
    public const PERIODS = ['this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year', 'last_year'];

    /** Sections a user can switch off on their own dashboard (key => label). */
    public const SECTIONS = [
        'stats' => 'Key figures',
        'cash_position' => 'Cash & bank balances',
        'sales_purchases' => 'Sales & Purchases',
        'top_items' => 'Top Selling Products',
        'payment_flow' => 'Payment Sent & Received',
        'top_customers' => 'Top Customers',
        'payment_methods' => 'Sales by Payment Method',
        'aging' => 'Receivables Aging',
        'modules' => 'Your Modules',
        'recent_invoices' => 'Recent invoices',
    ];

    public function savePreferences(\Illuminate\Http\Request $request)
    {
        $data = $request->validate([
            'visible' => ['nullable', 'array'],
            'visible.*' => ['string', \Illuminate\Validation\Rule::in(array_keys(self::SECTIONS))],
        ]);

        $visible = $data['visible'] ?? [];
        $hidden = array_values(array_diff(array_keys(self::SECTIONS), $visible));

        $request->user()->update(['dashboard_hidden' => $hidden ?: null]);

        return redirect()->route('app.dashboard')->with('status', __('Dashboard preferences saved.'));
    }

    /**
     * SUM of a money column over a query's documents, each converted to the
     * base currency at its own booking rate (1 for a base-currency one).
     */
    private function baseSum($query, string $column, string $base): float
    {
        return round((float) $query
            ->selectRaw("COALESCE(SUM({$column} * CASE WHEN currency IS NULL OR currency = ? THEN 1 ELSE COALESCE(NULLIF(exchange_rate, 0), 1) END), 0) as aggregate_total", [$base])
            ->value('aggregate_total'), 2);
    }

    public function index(\Illuminate\Http\Request $request)
    {
        $company = Auth::user()->company;

        $periodNames = [
            'this_month' => __('This month'), 'last_month' => __('Last month'), 'this_quarter' => __('This quarter'),
            'last_quarter' => __('Last quarter'), 'this_year' => __('This year'), 'last_year' => __('Last year'),
        ];
        $preset = in_array($request->query('period'), self::PERIODS, true) ? $request->query('period') : 'this_month';
        $period = $this->resolvePeriod(new \Illuminate\Http\Request(['period' => $preset]));
        $suffix = ' · '.$periodNames[$preset];
        $periodLabels = $preset === 'this_month'
            ? ['paid' => __('Paid this month'), 'expenses' => __('Expenses this month'), 'purchases' => __('Purchases this month'), 'profit' => __('Profit this month')]
            : ['paid' => __('Paid').$suffix, 'expenses' => __('Expenses').$suffix, 'purchases' => __('Purchases').$suffix, 'profit' => __('Profit').$suffix];

        $invoices = Invoice::query();
        $monthStart = $period['from'];
        $monthEnd = $period['to'];

        // Reuses the same GL-backed indirect-method figures the Income
        // Statement report shows, rather than a rough sales-minus-expenses
        // guess — this month's operating profit, exactly as an accountant
        // would read it there.
        $incomeStatement = app(FinancialReportService::class)->incomeStatement($company, $monthStart, $monthEnd);

        // Every money figure below sums Invoice/Bill amounts across the
        // whole company — a foreign-currency document would otherwise
        // blend its raw numbers into these home-screen totals the same
        // way it used to on the Sales Report / Customer-Supplier Balance
        // Summary / Aging reports before those were fixed. invoice_count/
        // overdue_count stay unfiltered below since a *count* has no
        // currency to blend.
        // Foreign-currency documents are included, each converted to the
        // base currency at its own booking rate, so the cards are one
        // currency and agree with the reports.
        $base = $company->currency;

        $stats = [
            'total_invoiced' => $this->baseSum((clone $invoices)->issued(), 'total', $base),
            'total_outstanding' => (clone $invoices)->whereIn('status', ['sent', 'partially_paid', 'overdue'])->get()->sum(fn (Invoice $i) => $i->balanceDueInBase($base)),
            'total_paid_this_month' => $this->baseSum((clone $invoices)->issued()->whereBetween('issue_date', [$monthStart->toDateString(), $monthEnd->toDateString()]), 'amount_paid', $base),
            'total_expenses_this_month' => Expense::counted()->whereBetween('expense_date', [$monthStart->toDateString(), $monthEnd->toDateString()])->sum('amount'),
            'total_purchases_this_month' => $this->baseSum(Bill::finalized()->whereBetween('bill_date', [$monthStart->toDateString(), $monthEnd->toDateString()]), 'total', $base),
            'foreign_documents' => (clone $invoices)->issued()->where('currency', '!=', $base)->count()
                + Bill::finalized()->whereBetween('bill_date', [$monthStart->toDateString(), $monthEnd->toDateString()])->where('currency', '!=', $base)->count(),
            'invoice_count' => (clone $invoices)->count(),
            'overdue_count' => (clone $invoices)->where('status', 'overdue')->count(),
            'open_quotations' => Quotation::whereIn('status', ['draft', 'issued'])->count(),
            'profit_this_month' => $incomeStatement['netProfit'],
            // "how this showing profit this month... where goes" — when
            // this month's profit is partly or entirely a reversal from
            // voiding a PRIOR month's bill/invoice/voucher (see
            // FinancialReportService::priorPeriodAdjustments()), flag it
            // here so the dashboard tile itself links straight to the
            // Income Statement's own explanation instead of leaving a
            // profit figure with no matching paid/expense/purchase amount
            // to explain it.
            'profit_this_month_has_adjustments' => $incomeStatement['priorPeriodAdjustments']->isNotEmpty(),
        ];

        $recentInvoices = Invoice::with('client')->latest('issue_date')->latest('id')->take(8)->get();

        $aging = $this->receivablesAging();
        $charts = $this->charts();

        // Every paid module's dashboard presence is gated the same way its
        // own routes are (permission + the company's plan or an admin
        // override actually carrying the feature) — the same
        // FeatureAccessService::enabled() check as EnsureModuleEnabled's
        // middleware, so a section never appears for a company that
        // hasn't installed it, and "anyModuleEnabled" decides whether the
        // shared "Your Modules" heading renders at all.
        $featureAccess = app(FeatureAccessService::class);
        $moduleGate = fn (string $key) => Auth::user()->hasPermission($key) && $featureAccess->enabled($company, $key);

        $charts['machineryEnabled'] = $moduleGate('machinery_equipment');
        if ($charts['machineryEnabled']) {
            $charts = array_merge($charts, $this->machineryCharts());
        }

        $charts['projectCashFlowEnabled'] = $moduleGate('project_cash_flow');
        if ($charts['projectCashFlowEnabled']) {
            $charts = array_merge($charts, $this->projectCashFlowChart());
        }

        $charts['restaurantEnabled'] = $moduleGate('restaurant');
        if ($charts['restaurantEnabled']) {
            $charts = array_merge($charts, $this->restaurantChart());
        }

        $charts['repairShopEnabled'] = $moduleGate('repair_shop');
        if ($charts['repairShopEnabled']) {
            $charts = array_merge($charts, $this->repairShopChart());
        }

        $charts['coffeeShopEnabled'] = $moduleGate('coffee_shop');
        if ($charts['coffeeShopEnabled']) {
            $charts = array_merge($charts, $this->coffeeShopChart());
        }

        $charts['payrollEnabled'] = $moduleGate('payroll');
        if ($charts['payrollEnabled']) {
            $charts = array_merge($charts, $this->payrollChart());
        }

        $charts['posEnabled'] = $moduleGate('pos');
        if ($charts['posEnabled']) {
            $charts = array_merge($charts, $this->posChart());
        }

        $charts['zatcaEnabled'] = $moduleGate('zatca');
        if ($charts['zatcaEnabled']) {
            $charts = array_merge($charts, $this->zatcaChart());
        }

        $charts['anyModuleEnabled'] = $charts['machineryEnabled'] || $charts['projectCashFlowEnabled']
            || $charts['restaurantEnabled'] || $charts['repairShopEnabled'] || $charts['coffeeShopEnabled']
            || $charts['payrollEnabled'] || $charts['posEnabled'] || $charts['zatcaEnabled'];

        $checklist = [
            ['label' => __('Add your company logo'), 'done' => (bool) $company->logo_path, 'route' => 'app.settings.index'],
            ['label' => __('Add your VAT number'), 'done' => (bool) $company->vat_number, 'route' => 'app.settings.index'],
            ['label' => __('Add a client'), 'done' => Client::exists(), 'route' => 'app.clients.create'],
            ['label' => __('Add an item or service'), 'done' => Item::exists(), 'route' => 'app.items.create'],
            ['label' => __('Create your first invoice'), 'done' => Invoice::exists(), 'route' => 'app.invoices.create'],
            ['label' => __('Record your first expense'), 'done' => Expense::exists(), 'route' => 'app.expenses.create'],
        ];

        // Audit finding LOW-32: ZATCA e-invoicing compliance is central
        // to this product, yet the onboarding checklist never mentioned
        // it — a company could tick off everything above and still be
        // issuing invoices with no CSID, no clearance, no compliance at
        // all. Only shown when the plan actually includes ZATCA Phase 2;
        // isZatcaOnboarded() would otherwise sit permanently unchecked
        // for a company whose plan doesn't carry the feature at all.
        if ($company->hasFeature('zatca_phase2')) {
            $checklist[] = ['label' => __('Complete ZATCA e-invoicing setup'), 'done' => $company->isZatcaOnboarded(), 'route' => 'app.zatca.dashboard'];
        }

        $vatDue = $this->vatDueNotice($company);
        $zatcaSlaWarning = $this->zatcaSlaWarning($company);

        // Only ever shown once a company actually has a custody account —
        // most never will, and an always-present "0.00" tile would just be
        // noise for them.
        $custodyAccounts = BankAccount::where('is_personal', true)->get();
        $stats['custody_outstanding'] = $custodyAccounts->isNotEmpty()
            ? $custodyAccounts->sum(fn ($a) => $a->currentBalance())
            : null;

        $cashPosition = Auth::user()->hasPermission('cash_banks') ? $this->cashPosition($company) : null;

        $hiddenSections = array_values(array_intersect((array) Auth::user()->dashboard_hidden, array_keys(self::SECTIONS)));

        return view('user.dashboard', compact('preset', 'periodNames', 'periodLabels', 'company', 'cashPosition', 'stats', 'recentInvoices', 'aging', 'checklist', 'charts', 'vatDue', 'zatcaSlaWarning', 'hiddenSections'));
    }

    /**
     * What is in the bank and in the tills right now, from the ledger — the
     * same balance the Bank Accounts page shows. Personal custody accounts are
     * left out (they have their own card), and so are inactive accounts with
     * nothing in them. The headline total adds only accounts held in the
     * company's own currency, since adding SAR to USD would be meaningless.
     *
     * @return array{accounts: \Illuminate\Support\Collection, total: float, has_foreign: bool}|null
     */
    private function cashPosition(\App\Models\Company $company): ?array
    {
        $accounts = BankAccount::where('is_personal', false)->orderBy('name')->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $movement = \App\Models\JournalEntryLine::query()
            ->whereIn('account_id', $accounts->pluck('account_id')->filter())
            ->selectRaw('account_id, SUM(debit) - SUM(credit) AS net')
            ->groupBy('account_id')
            ->pluck('net', 'account_id');

        $rows = $accounts->map(fn (BankAccount $a) => [
            'account' => $a,
            'balance' => round((float) $a->opening_balance + (float) ($movement[$a->account_id] ?? 0), 2),
            'currency' => $a->currency ?: $company->currency,
        ])->filter(fn (array $r) => $r['account']->is_active || abs($r['balance']) > 0.004)->values();

        if ($rows->isEmpty()) {
            return null;
        }

        return [
            'accounts' => $rows,
            'total' => (float) $rows->where('currency', $company->currency)->sum('balance'),
            'has_foreign' => $rows->contains(fn (array $r) => $r['currency'] !== $company->currency),
        ];
    }

    /**
     * The most recently ENDED VAT period's filing status, shown as a
     * dashboard banner once it's due soon or overdue and still unfiled
     * — so "manage VAT easily" means the user is actually told when a
     * return is coming due, not only shown a report they have to
     * remember to go check.
     *
     * Deliberately NOT "the period containing today" — a period's
     * filing deadline falls a month *after* it ends (ZATCA's rule), so
     * by the time Q1 (Jan-Mar)'s 30 Apr deadline arrives, "today" is
     * already inside Q2's own date range; the period whose deadline
     * actually matters right now is always the *previous* one, not
     * today's own period (which isn't due for months yet).
     *
     * Only ever looks at that one most-recently-ended period, not a
     * whole back-catalog of quarters — a company adopting this tool
     * mid-year, with no VatReturnPeriod recorded for quarters before
     * they started, would otherwise get permanently nagged about every
     * one of them. More than 45 days overdue is treated as exactly
     * that kind of pre-existing gap, not something to keep surfacing.
     */
    private function vatDueNotice($company): ?array
    {
        if (! Auth::user()->hasPermission('reports') || ! $company->hasFeature('vat_return_report')) {
            return null;
        }

        $frequency = $company->vat_filing_frequency;
        $current = VatPeriods::periodContaining($frequency, now());
        $period = VatPeriods::periodContaining($frequency, $current['start']->copy()->subDay());

        $filed = VatReturnPeriod::where('company_id', $company->id)
            ->whereDate('period_start', $period['start']->toDateString())
            ->whereDate('period_end', $period['end']->toDateString())
            ->exists();

        $dueInDays = VatPeriods::dueInDays($period);

        // Same gap books_start_date closes on the VAT Returns status
        // list: a period ending before this company's own books began
        // isn't a period this company ever owed a return for.
        if ($filed || $dueInDays > 15 || $dueInDays < -45 || ($company->books_start_date && $period['end']->lt($company->books_start_date))) {
            return null;
        }

        return $period + ['overdue' => VatPeriods::isOverdue($period)];
    }

    /**
     * ZATCA requires a simplified (B2C) tax invoice to be REPORTED
     * within 24 hours of issuance — unlike a standard (B2B) invoice,
     * which is cleared before it ever reaches the buyer, a simplified
     * invoice is a real compliance deadline the company can quietly
     * blow through if its chosen sync frequency (or a failing sync job)
     * leaves invoices sitting unsynced. Nothing in the codebase tracked
     * this at all before — ZatcaSyncInvoices only runs the configured
     * cadence, with no notion of "this one is now overdue". Surfacing
     * it here, the same way vatDueNotice() already surfaces an overdue
     * VAT filing, gives the company an actual warning instead of
     * silent non-compliance.
     *
     * created_at (not issue_date, which is date-only) is used as the
     * issuance instant — the same convention ZatcaXmlGenerator itself
     * already relies on for cbc:IssueTime.
     */
    private function zatcaSlaWarning(Company $company): ?array
    {
        if (! Auth::user()->hasPermission('zatca') || ! $company->zatca_sync_b2c || ! $company->isZatcaOnboarded()) {
            return null;
        }

        $pending = Invoice::where('company_id', $company->id)
            ->where('type', 'simplified')
            ->issued()
            ->whereDoesntHave('zatcaInvoiceLogs', fn ($q) => $q->whereIn('status', ['cleared', 'reported']))
            ->where('created_at', '<=', now()->subHours(18))
            ->orderBy('created_at')
            ->get(['id', 'created_at']);

        if ($pending->isEmpty()) {
            return null;
        }

        $oldestHours = (int) now()->diffInHours($pending->first()->created_at, true);

        return [
            'count' => $pending->count(),
            'oldest_hours' => $oldestHours,
            'breached' => $oldestHours >= 24,
        ];
    }

    private function receivablesAging(): array
    {
        $outstanding = Invoice::with('client')
            ->whereIn('status', ['sent', 'partially_paid', 'overdue'])
            ->get();

        $buckets = ['current' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_plus' => 0.0];

        foreach ($outstanding as $invoice) {
            $balance = $invoice->balanceDue();
            if ($balance <= 0) {
                continue;
            }

            $daysOverdue = $invoice->due_date ? now()->diffInDays($invoice->due_date, false) * -1 : -1;

            if ($daysOverdue <= 0) {
                $buckets['current'] += $balance;
            } elseif ($daysOverdue <= 30) {
                $buckets['1_30'] += $balance;
            } elseif ($daysOverdue <= 60) {
                $buckets['31_60'] += $balance;
            } else {
                $buckets['61_plus'] += $balance;
            }
        }

        return $buckets;
    }

    /**
     * Every series here is fetched as plain rows and grouped in PHP
     * (Collection::groupBy) rather than a raw SQL GROUP BY — the same
     * approach receivablesAging() already uses — so this stays portable
     * across whatever database driver the deployment uses instead of
     * leaning on a driver-specific DATE()/GROUP BY dialect, and a 7-day
     * window keeps every one of these a small, cheap fetch.
     */
    private function charts(): array
    {
        $company = Auth::user()->company;
        $since7 = now()->subDays(6)->startOfDay();
        $since30 = now()->subDays(29)->startOfDay();
        $since90 = now()->subDays(89)->startOfDay();

        $days = collect(range(6, 0))->map(fn ($i) => now()->subDays($i)->toDateString());
        $dayLabels = $days->map(fn ($d) => Carbon::parse($d)->translatedFormat('M j'))->all();

        // Every figure in this method is in the base currency: a foreign
        // document converts at its own booking rate, and a foreign payment
        // at the rate it was made at (falling back to the document's).
        $base = $company->currency;
        $payBase = fn ($payment, $document) => (float) $payment->amount
            * ($document->rateToBase($base) === 1.0 ? 1.0 : ((float) $payment->exchange_rate ?: $document->rateToBase($base)));

        $invoicesByDay = Invoice::issued()->where('issue_date', '>=', $since7)->get(['issue_date', 'total', 'currency', 'exchange_rate'])
            ->groupBy(fn ($i) => $i->issue_date->toDateString())->map(fn ($g) => $g->sum(fn (Invoice $i) => $i->totalInBase($base)));
        $billsByDay = Bill::finalized()->where('bill_date', '>=', $since7)->get(['bill_date', 'total', 'currency', 'exchange_rate'])
            ->groupBy(fn ($b) => $b->bill_date->toDateString())->map(fn ($g) => $g->sum(fn (Bill $b) => $b->totalInBase($base)));
        $receivedByDay = InvoicePayment::where('paid_at', '>=', $since7)->whereHas('invoice')->with('invoice:id,currency,exchange_rate')->get(['invoice_id', 'paid_at', 'amount', 'exchange_rate'])
            ->groupBy(fn ($p) => $p->paid_at->toDateString())->map(fn ($g) => $g->sum(fn ($p) => $payBase($p, $p->invoice)));
        $sentByDay = BillPayment::where('paid_at', '>=', $since7)->whereHas('bill')->with('bill:id,currency,exchange_rate')->get(['bill_id', 'paid_at', 'amount', 'exchange_rate'])
            ->groupBy(fn ($p) => $p->paid_at->toDateString())->map(fn ($g) => $g->sum(fn ($p) => $payBase($p, $p->bill)));

        $salesPurchases = [
            'labels' => $dayLabels,
            'sales' => $days->map(fn ($d) => round((float) ($invoicesByDay[$d] ?? 0), 2))->all(),
            'purchases' => $days->map(fn ($d) => round((float) ($billsByDay[$d] ?? 0), 2))->all(),
        ];

        $paymentFlow = [
            'labels' => $dayLabels,
            'received' => $days->map(fn ($d) => round((float) ($receivedByDay[$d] ?? 0), 2))->all(),
            'sent' => $days->map(fn ($d) => round((float) ($sentByDay[$d] ?? 0), 2))->all(),
        ];

        $topItems = InvoiceItem::whereHas('invoice', fn ($q) => $q->issued()->where('issue_date', '>=', $since30))
            ->with('invoice:id,currency,exchange_rate')
            ->get(['invoice_id', 'item_id', 'description', 'line_total'])
            ->groupBy(fn ($line) => $line->item_id ?? 'row:'.$line->description)
            ->map(fn ($group) => ['label' => $group->first()->description, 'total' => round((float) $group->sum(fn ($line) => (float) $line->line_total * $line->invoice->rateToBase($base)), 2)])
            ->sortByDesc('total')
            ->take(5)
            ->values();

        $topCustomers = Invoice::issued()->where('issue_date', '>=', $since90)
            ->with('client:id,name')
            ->get(['client_id', 'total', 'currency', 'exchange_rate'])
            ->groupBy('client_id')
            ->map(fn ($group) => ['label' => $group->first()->client?->display_name ?? __('Walk-in'), 'total' => round((float) $group->sum(fn (Invoice $i) => $i->totalInBase($base)), 2)])
            ->sortByDesc('total')
            ->take(5)
            ->values();

        $paymentMethods = InvoicePayment::where('paid_at', '>=', $since90)
            ->whereHas('invoice')->with('invoice:id,currency,exchange_rate')
            ->get(['invoice_id', 'method', 'amount', 'exchange_rate'])
            ->groupBy(fn ($p) => $p->method ?: 'other')
            ->map(fn ($group) => (float) $group->sum(fn ($p) => $payBase($p, $p->invoice)))
            ->sortByDesc(fn ($amount) => $amount);

        return [
            'salesPurchases' => $salesPurchases,
            'paymentFlow' => $paymentFlow,
            'topItems' => $topItems,
            'topCustomers' => $topCustomers,
            'paymentMethods' => $paymentMethods,
        ];
    }

    /**
     * Fleet status breakdown, revenue vs. running cost per machine, and a
     * 6-month rental/sale revenue trend — mirrors charts()'s own
     * fetch-then-group-in-PHP approach rather than a driver-specific SQL
     * GROUP BY.
     */
    private function machineryCharts(): array
    {
        $company = Auth::user()->company;
        $statusLabels = [
            'available' => __('Available'), 'rented_out' => __('Rented out'), 'deployed' => __('Deployed'),
            'maintenance' => __('Maintenance'), 'sold' => __('Sold'), 'retired' => __('Retired'),
        ];

        $countsByStatus = MachineryAsset::get(['status'])->countBy('status');
        $fleetStatus = collect($statusLabels)
            ->map(fn ($label, $key) => ['label' => $label, 'count' => (int) ($countsByStatus[$key] ?? 0)])
            ->filter(fn ($row) => $row['count'] > 0)
            ->values();

        $topMachines = MachineryAsset::orderBy('name')->get()
            ->map(fn (MachineryAsset $asset) => [
                'label' => $asset->name,
                'revenue' => round($asset->totalRevenue(), 2),
                'cost' => round($asset->totalRunningCost(), 2),
            ])
            ->sortByDesc('revenue')
            ->take(8)
            ->values();

        $since6Months = now()->subMonths(5)->startOfMonth();
        $months = collect(range(5, 0))->map(fn ($i) => now()->subMonths($i)->format('Y-m'));
        $monthLabels = $months->map(fn ($m) => Carbon::createFromFormat('Y-m', $m)->translatedFormat('M Y'));

        $revenueByMonth = Invoice::whereNotNull('machinery_asset_id')
            ->issued()
            ->where('issue_date', '>=', $since6Months)
            ->get(['issue_date', 'total', 'currency', 'exchange_rate'])
            ->groupBy(fn ($i) => $i->issue_date->format('Y-m'))
            ->map(fn ($g) => $g->sum(fn (Invoice $i) => $i->totalInBase($company->currency)));

        $revenueTrend = [
            'labels' => $monthLabels->all(),
            'revenue' => $months->map(fn ($m) => round((float) ($revenueByMonth[$m] ?? 0), 2))->all(),
        ];

        return [
            'machineryFleetStatus' => $fleetStatus,
            'machineryTopMachines' => $topMachines,
            'machineryRevenueTrend' => $revenueTrend,
        ];
    }

    /** Revenue vs. costs for the top 6 projects by revenue, all time. */
    private function projectCashFlowChart(): array
    {
        $projects = Project::orderBy('name')->get()
            ->map(fn (Project $p) => [
                'label' => $p->name,
                'revenue' => round($p->revenue(), 2),
                'costs' => round($p->costs(), 2),
            ])
            ->sortByDesc('revenue')
            ->take(6)
            ->values();

        return ['projectCashFlowTopProjects' => $projects];
    }

    /** Order counts by status, last 30 days. */
    private function restaurantChart(): array
    {
        $statusLabels = [
            'open' => __('Open'), 'kitchen' => __('In kitchen'), 'ready' => __('Ready'),
            'completed' => __('Completed'), 'cancelled' => __('Cancelled'),
        ];

        $counts = RestaurantOrder::where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->get(['status'])->countBy('status');

        $data = collect($statusLabels)
            ->map(fn ($label, $key) => ['label' => $label, 'count' => (int) ($counts[$key] ?? 0)])
            ->filter(fn ($row) => $row['count'] > 0)
            ->values();

        return ['restaurantOrdersByStatus' => $data];
    }

    /** Job counts by status, last 30 days. */
    private function repairShopChart(): array
    {
        $statusLabels = [
            'received' => __('Received'), 'diagnosing' => __('Diagnosing'), 'awaiting_approval' => __('Awaiting approval'),
            'in_repair' => __('In repair'), 'ready' => __('Ready'), 'collected' => __('Collected'), 'cancelled' => __('Cancelled'),
        ];

        $counts = RepairJob::where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->get(['status'])->countBy('status');

        $data = collect($statusLabels)
            ->map(fn ($label, $key) => ['label' => $label, 'count' => (int) ($counts[$key] ?? 0)])
            ->filter(fn ($row) => $row['count'] > 0)
            ->values();

        return ['repairJobsByStatus' => $data];
    }

    /** Loyalty program top-ups vs. redemptions, by amount, last 30 days. */
    private function coffeeShopChart(): array
    {
        $typeLabels = ['top_up' => __('Top-ups'), 'redeem' => __('Redemptions')];

        $byType = LoyaltyCardTransaction::where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->get(['type', 'amount'])->groupBy('type')->map(fn ($group) => round((float) $group->sum('amount'), 2));

        $data = collect($typeLabels)
            ->map(fn ($label, $key) => ['label' => $label, 'amount' => abs((float) ($byType[$key] ?? 0))])
            ->filter(fn ($row) => $row['amount'] > 0)
            ->values();

        return ['loyaltyTransactionsByType' => $data];
    }

    /** Gross vs. net pay across the last 6 payroll runs. */
    private function payrollChart(): array
    {
        $runs = PayrollRun::orderByDesc('pay_date')->take(6)->get(['pay_date', 'total_gross', 'total_net'])
            ->sortBy('pay_date')->values();

        return ['payrollTrend' => [
            'labels' => $runs->map(fn ($r) => $r->pay_date->translatedFormat('M Y'))->all(),
            'gross' => $runs->map(fn ($r) => round((float) $r->total_gross, 2))->all(),
            'net' => $runs->map(fn ($r) => round((float) $r->total_net, 2))->all(),
        ]];
    }

    /** Completed sales total by day, last 7 days. */
    private function posChart(): array
    {
        $since7 = now()->subDays(6)->startOfDay();
        $days = collect(range(6, 0))->map(fn ($i) => now()->subDays($i)->toDateString());
        $dayLabels = $days->map(fn ($d) => Carbon::parse($d)->translatedFormat('M j'));

        $salesByDay = PosSale::whereNull('voided_at')->where('created_at', '>=', $since7)->get(['created_at', 'total'])
            ->groupBy(fn ($s) => $s->created_at->toDateString())->map->sum('total');

        return ['posSalesTrend' => [
            'labels' => $dayLabels->all(),
            'sales' => $days->map(fn ($d) => round((float) ($salesByDay[$d] ?? 0), 2))->all(),
        ]];
    }

    /** Submissions by status, last 30 days. */
    private function zatcaChart(): array
    {
        $statusLabels = ['cleared' => __('Cleared'), 'reported' => __('Reported'), 'failed' => __('Failed')];

        $counts = ZatcaInvoiceLog::where('submitted_at', '>=', now()->subDays(29)->startOfDay())
            ->get(['status'])->countBy('status');

        $data = collect($statusLabels)
            ->map(fn ($label, $key) => ['label' => $label, 'count' => (int) ($counts[$key] ?? 0)])
            ->filter(fn ($row) => $row['count'] > 0)
            ->values();

        return ['zatcaSubmissionsByStatus' => $data];
    }
}
