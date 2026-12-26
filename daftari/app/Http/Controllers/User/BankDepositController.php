<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\BankTransferReceipt;
use App\Models\ReceiptVoucher;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A deposit slip: the cash and cleared cheques a company has been holding
 * in a cash account are taken to the bank in one go. The books show one
 * transfer (cash -> bank) for the total, exactly like the single line the
 * bank statement shows, and the receipts it carried are recorded against it.
 */
class BankDepositController extends Controller
{
    public function create(Request $request)
    {
        $companyId = Auth::user()->company_id;
        $cashAccounts = BankAccount::where('company_id', $companyId)->where('is_active', true)->where('type', 'cash')->orderBy('name')->get();
        $bankAccounts = BankAccount::where('company_id', $companyId)->where('is_active', true)->where('type', 'bank')->orderBy('name')->get();

        $from = $request->filled('from') ? $cashAccounts->firstWhere('id', (int) $request->query('from')) : null;

        return view('user.bank-deposits.create', [
            'cashAccounts' => $cashAccounts,
            'bankAccounts' => $bankAccounts,
            'from' => $from,
            'receipts' => $from ? $this->undeposited($from) : collect(),
            // One figure per cash account so the user can see where money is waiting.
            'waiting' => $cashAccounts->mapWithKeys(fn ($a) => [$a->id => $this->undeposited($a)->sum('amount')]),
        ]);
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'from_bank_account_id' => ['required', 'integer'],
            'to_bank_account_id' => ['required', 'integer', 'different:from_bank_account_id'],
            'date' => ['required', 'date'],
            'slip_reference' => ['nullable', 'string', 'max:100'],
            'receipt_ids' => ['required', 'array', 'min:1'],
            'receipt_ids.*' => ['integer'],
        ], ['receipt_ids.required' => __('Tick at least one receipt to deposit.')]);

        $from = BankAccount::where('company_id', $companyId)->where('type', 'cash')->findOrFail($data['from_bank_account_id']);
        $to = BankAccount::where('company_id', $companyId)->where('type', 'bank')->findOrFail($data['to_bank_account_id']);

        $transfer = DB::transaction(function () use ($data, $from, $to, $companyId, $ledger) {
            // Only receipts that are still waiting in this cash account; ids from anywhere else are refused.
            $receipts = $this->undeposited($from)->whereIn('id', $data['receipt_ids'])->values();

            if ($receipts->count() !== count(array_unique($data['receipt_ids']))) {
                throw ValidationException::withMessages(['receipt_ids' => __('One or more of those receipts is no longer waiting in :account (it may already be on another deposit).', ['account' => $from->name])]);
            }

            $total = round((float) $receipts->sum('amount'), 2);
            $notes = __('Deposit slip').(! empty($data['slip_reference']) ? ' '.$data['slip_reference'] : '').' — '.$receipts->pluck('voucher_number')->implode(', ');

            $transfer = BankTransfer::create([
                'company_id' => $companyId,
                'from_bank_account_id' => $from->id,
                'to_bank_account_id' => $to->id,
                'amount' => $total,
                'date' => $data['date'],
                'notes' => mb_substr($notes, 0, 2000),
                'status' => 'issued',
                'created_by' => Auth::id(),
            ]);
            $ledger->postBankTransfer($transfer);

            foreach ($receipts as $receipt) {
                BankTransferReceipt::create(['company_id' => $companyId, 'bank_transfer_id' => $transfer->id, 'receipt_voucher_id' => $receipt->id]);
            }

            return $transfer;
        });

        AuditLog::record('bank_deposit.create', $transfer, __('Deposited :amount from :from to :to (:n receipts)', ['amount' => $transfer->amount, 'from' => $from->name, 'to' => $to->name, 'n' => $transfer->receipts()->count()]));

        return redirect()->route('app.bank-transfers.show', $transfer)->with('status', __('Deposit recorded.'));
    }

    /** Issued receipts sitting in this cash account that no deposit has carried to the bank yet. */
    private function undeposited(BankAccount $cash)
    {
        return ReceiptVoucher::where('company_id', $cash->company_id)
            ->where('bank_account_id', $cash->id)
            ->where('status', 'issued')
            ->whereDoesntHave('deposit')
            ->orderBy('date')->orderBy('id')
            ->get()
            ->reject(fn (ReceiptVoucher $r) => $r->isUnclearedCheque());
    }
}
