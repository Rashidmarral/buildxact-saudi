<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\PettyCashCount;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Imprest petty cash: a cash account with a fixed float. Spending (through
 * expenses/payment vouchers paid from that account) draws the balance down;
 * "Replenish" tops it back up to the float from another account, and
 * "Count" reconciles the physical cash to the books — a difference is
 * posted to expenses (short) or other income (over) so the books always
 * equal what is really in the tin.
 */
class PettyCashController extends Controller
{
    public function index()
    {
        $floats = BankAccount::whereNotNull('imprest_amount')->where('is_active', true)->orderBy('name')->get();

        return view('user.petty-cash.index', [
            'floats' => $floats,
            'candidates' => BankAccount::where('type', 'cash')->whereNull('imprest_amount')->where('is_active', true)->orderBy('name')->get(),
            'sources' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'counts' => PettyCashCount::with('bankAccount', 'company')->latest('counted_on')->latest('id')->take(15)->get(),
        ]);
    }

    public function setFloat(Request $request)
    {
        $data = $request->validate([
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', Auth::user()->company_id)],
            'imprest_amount' => ['nullable', 'numeric', 'min:0.01', 'max:99999999'],
        ]);

        $account = BankAccount::findOrFail($data['bank_account_id']);
        $account->update(['imprest_amount' => $data['imprest_amount'] ?? null]);
        AuditLog::record('petty_cash.float', $account, __('Set petty cash float of :name to :amount', ['name' => $account->name, 'amount' => $data['imprest_amount'] ?? '—']));

        return back()->with('status', $data['imprest_amount'] ?? null ? __('Petty cash float set.') : __('Petty cash float removed.'));
    }

    public function replenish(Request $request, BankAccount $bankAccount, LedgerPostingService $ledger)
    {
        abort_unless($bankAccount->imprest_amount !== null, 404);

        $data = $request->validate([
            'from_bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', Auth::user()->company_id)],
            'date' => ['required', 'date'],
        ]);

        if ((int) $data['from_bank_account_id'] === $bankAccount->id) {
            return back()->withErrors(['replenish' => __('Choose a different account to fund the float from.')]);
        }

        $shortfall = round((float) $bankAccount->imprest_amount - $bankAccount->currentBalance(), 2);
        if ($shortfall <= 0.004) {
            return back()->withErrors(['replenish' => __('The float is already full — nothing to replenish.')]);
        }

        try {
            $transfer = DB::transaction(function () use ($data, $bankAccount, $shortfall, $ledger) {
                $transfer = BankTransfer::create([
                    'from_bank_account_id' => $data['from_bank_account_id'], 'to_bank_account_id' => $bankAccount->id, 'amount' => $shortfall,
                    'date' => $data['date'], 'notes' => __('Petty cash replenishment'), 'created_by' => Auth::id(), 'status' => 'issued',
                ]);
                $ledger->postBankTransfer($transfer);

                return $transfer;
            });
        } catch (PeriodLockedException $e) {
            return back()->withErrors(['replenish' => $e->getMessage()]);
        }

        AuditLog::record('petty_cash.replenish', $transfer, __('Replenished petty cash :name by :amount', ['name' => $bankAccount->name, 'amount' => number_format($shortfall, 2)]));

        return back()->with('status', __('Replenished by :amount.', ['amount' => number_format($shortfall, 2)]));
    }

    public function count(Request $request, BankAccount $bankAccount, LedgerPostingService $ledger)
    {
        abort_unless($bankAccount->imprest_amount !== null, 404);

        $data = $request->validate([
            'counted_amount' => ['required', 'numeric', 'min:0'],
            'counted_on' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $company = Auth::user()->company;
        $book = round($bankAccount->currentBalance(), 2);
        $counted = round((float) $data['counted_amount'], 2);
        $difference = round($counted - $book, 2);
        $cash = $bankAccount->glAccount();

        if ($difference != 0.0) {
            $shortage = $difference < 0;
            $other = $shortage ? AccountMapping::resolve($company->id, 'DEFAULT_OPERATING_EXPENSES') : AccountMapping::resolve($company->id, 'OTHER_INCOME_DEFAULT');

            if (! $cash || ! $other) {
                return back()->withErrors(['count' => __('Cannot post the difference: the cash account or the expense / other income account mapping is missing.')]);
            }
        }

        try {
            DB::transaction(function () use ($data, $bankAccount, $company, $book, $counted, $difference, $cash, $ledger, &$other) {
                if ($difference != 0.0) {
                    $abs = abs($difference);
                    $ledger->postManual(
                        $company,
                        __('Petty cash count difference — :name (:kind)', ['name' => $bankAccount->name, 'kind' => $difference < 0 ? __('short') : __('over')]),
                        new \DateTime($data['counted_on']),
                        $difference < 0
                            ? [['account_id' => $other->id, 'debit' => $abs], ['account_id' => $cash->id, 'credit' => $abs]]
                            : [['account_id' => $cash->id, 'debit' => $abs], ['account_id' => $other->id, 'credit' => $abs]]
                    );
                }

                PettyCashCount::create([
                    'company_id' => $company->id, 'bank_account_id' => $bankAccount->id, 'created_by' => Auth::id(), 'counted_on' => $data['counted_on'],
                    'book_balance' => $book, 'counted_amount' => $counted, 'difference' => $difference, 'note' => $data['note'] ?? null,
                ]);
            });
        } catch (PeriodLockedException $e) {
            return back()->withErrors(['count' => $e->getMessage()]);
        }

        return back()->with('status', $difference == 0.0 ? __('Count matches the books.') : __('Count recorded; a difference of :d was posted.', ['d' => number_format($difference, 2)]));
    }
}
