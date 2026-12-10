<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\AmortizationSchedule;
use App\Models\AuditLog;
use App\Models\CostCenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AmortizationScheduleController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $schedules = AmortizationSchedule::with(['balanceAccount', 'targetAccount'])
            ->withSum(['entries as posted_sum' => fn ($q) => $q->whereNotNull('posted_at')], 'amount')
            ->orderByDesc('id')->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.amortization-schedules.index', compact('schedules'));
    }

    public function create()
    {
        $accounts = Auth::user()->company->accounts()->where('is_active', true)->orderBy('code')->get();

        return view('user.amortization-schedules.create', [
            'accounts' => $accounts,
            'costCenters' => CostCenter::where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Auth::user()->company_id;
        $activeAccount = Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true);

        $data = $request->validate([
            'type' => ['required', Rule::in([AmortizationSchedule::TYPE_PREPAID, AmortizationSchedule::TYPE_DEFERRED])],
            'title' => ['required', 'string', 'max:255'],
            'total_amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'start_date' => ['required', 'date'],
            'periods' => ['required', 'integer', 'min:2', 'max:120'],
            'balance_account_id' => ['required', $activeAccount],
            'target_account_id' => ['required', $activeAccount, 'different:balance_account_id'],
            'cost_center_id' => ['nullable', Rule::exists('cost_centers', 'id')->where('company_id', $companyId)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $prepaid = $data['type'] === AmortizationSchedule::TYPE_PREPAID;
        $company = Auth::user()->company;
        $balance = $company->accounts()->findOrFail($data['balance_account_id']);
        $target = $company->accounts()->findOrFail($data['target_account_id']);

        if ($balance->type !== ($prepaid ? 'asset' : 'liability')) {
            throw ValidationException::withMessages(['balance_account_id' => $prepaid
                ? __('The prepaid balance account must be an asset account.')
                : __('The deferred revenue account must be a liability account.')]);
        }

        if ($target->type !== ($prepaid ? 'expense' : 'revenue')) {
            throw ValidationException::withMessages(['target_account_id' => $prepaid
                ? __('The target account must be an expense account.')
                : __('The target account must be a revenue account.')]);
        }

        $schedule = DB::transaction(function () use ($data) {
            $schedule = AmortizationSchedule::create($data + ['created_by' => Auth::id(), 'status' => 'active']);
            $schedule->entries()->createMany(
                AmortizationSchedule::buildGrid((float) $data['total_amount'], (int) $data['periods'], \Illuminate\Support\Carbon::parse($data['start_date']))
            );

            return $schedule;
        });

        AuditLog::record('amortization_schedule.create', $schedule, __('Created amortization schedule ":title" (:total over :periods months)', [
            'title' => $schedule->title, 'total' => $schedule->total_amount, 'periods' => $schedule->periods,
        ]));

        return redirect()->route('app.amortization-schedules.show', $schedule)->with('status', __('Schedule created. Due periods are posted automatically each morning.'));
    }

    public function show(AmortizationSchedule $amortizationSchedule)
    {
        $amortizationSchedule->load(['entries.journalEntry', 'balanceAccount', 'targetAccount']);

        return view('user.amortization-schedules.show', ['schedule' => $amortizationSchedule]);
    }

    /** Posts every period already due now instead of waiting for the daily run. */
    public function postDue(AmortizationSchedule $amortizationSchedule): RedirectResponse
    {
        abort_unless($amortizationSchedule->status === 'active', 404);

        $posted = 0;

        try {
            foreach ($amortizationSchedule->entries()->whereNull('posted_at')->whereDate('period_date', '<=', now()->toDateString())->get() as $entry) {
                $amortizationSchedule->postEntry($entry);
                $posted++;
            }
        } catch (PeriodLockedException|InvalidArgumentException $e) {
            return back()->withErrors(['post' => $e->getMessage()]);
        }

        if ($posted) {
            AuditLog::record('amortization_schedule.post', $amortizationSchedule, __('Posted :count amortization period(s) for ":title"', ['count' => $posted, 'title' => $amortizationSchedule->title]));
        }

        return back()->with('status', $posted ? __(':count period(s) posted.', ['count' => $posted]) : __('Nothing is due yet.'));
    }

    /** Stops future periods; periods already posted stay in the ledger. */
    public function cancel(AmortizationSchedule $amortizationSchedule): RedirectResponse
    {
        abort_unless($amortizationSchedule->status === 'active', 404);

        DB::transaction(function () use ($amortizationSchedule) {
            $amortizationSchedule->entries()->whereNull('posted_at')->delete();
            $amortizationSchedule->update(['status' => 'cancelled']);
        });

        AuditLog::record('amortization_schedule.cancel', $amortizationSchedule, __('Cancelled amortization schedule ":title"', ['title' => $amortizationSchedule->title]));

        return back()->with('status', __('Schedule cancelled. Periods already posted are unchanged.'));
    }
}
