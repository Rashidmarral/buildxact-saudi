<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesApprovalSeparation;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\GroupsVouchersByPayee;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\PaymentVoucher;
use App\Models\Project;
use App\Models\SubcontractPayment;
use App\Models\Supplier;
use App\Services\Accounting\LedgerPostingService;
use App\Services\MpdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentVoucherController extends Controller
{
    use EnforcesApprovalSeparation, EnforcesStorageQuota, ExportsCsv, GroupsVouchersByPayee, ResolvesPerPage;

    /**
     * "there is no option to get total amount paid" for a supplier across
     * however many separate vouchers were issued to them — adds
     * supplier/client/date filters plus a total over exactly what's
     * filtered (status='issued' only, matching every other total in this
     * app — a voided voucher never counted as real money paid).
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('q'));

        $query = PaymentVoucher::with('bankAccount', 'client', 'supplier')
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->query('to')))
            ->when($search !== '', fn ($q) => $this->applyPayeeSearch($q, $search));

        $total = (clone $query)->where('status', 'issued')->sum('amount');

        // "download the report on ... payment vouchers to download all
        // the records on show page" — exports every row the current
        // filters match, not just checked rows, independent of pagination.
        if ($request->query('export') === 'csv') {
            $vouchers = (clone $query)->latest('date')->latest('id')->get();

            return $this->csvResponse('payment-vouchers.csv', $this->csvHeader(), $vouchers->map(fn ($v) => $this->csvRow($v)));
        }

        $vouchers = $query->latest('date')->latest('id')->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.payment-vouchers.index', [
            'vouchers' => $vouchers,
            'total' => $total,
            'suppliers' => Supplier::orderBy('name')->get(),
            'clients' => Client::orderBy('name')->get(),
            'filters' => $request->only('supplier_id', 'client_id', 'from', 'to', 'q'),
        ]);
    }

    private function csvHeader(): array
    {
        return [__('Voucher'), __('Date'), __('Paid to'), __('Bank/Cash account'), __('Amount'), __('Method'), __('Status')];
    }

    private function csvRow(PaymentVoucher $voucher): array
    {
        return [
            $voucher->voucher_number,
            $voucher->date->format('Y-m-d'),
            $voucher->payee_name,
            $voucher->bankAccount?->name,
            number_format((float) $voucher->totalAmount(), 2, '.', ''),
            $voucher->method,
            $voucher->status,
        ];
    }

    /**
     * "there is option to get 1 single payment voucher for whole amount"
     * — a company that paid a supplier across several separate vouchers
     * (a subcontractor's progress payments, say) can bundle exactly the
     * filtered set into one branded PDF: every voucher listed with its
     * own date/reference/amount, plus a grand total — the document to
     * hand the supplier as a consolidated payment summary, without
     * re-entering anything. No longer requires a supplier/client filter —
     * "download all the records" with no party picked bundles the whole
     * (possibly company-wide) filtered list the same way.
     */
    public function summaryPdf(Request $request, MpdfRenderer $renderer)
    {
        $company = Auth::user()->company;
        $search = trim((string) $request->query('q'));
        $searchLabel = trim((string) $request->query('label')) ?: $search;

        $vouchers = PaymentVoucher::with('bankAccount')
            ->where('status', 'issued')
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->query('to')))
            ->when($search !== '', fn ($q) => $this->applyPayeeSearch($q, $search))
            ->orderBy('date')
            ->get();

        $party = $request->filled('supplier_id') ? Supplier::find($request->integer('supplier_id')) : Client::find($request->integer('client_id'));
        $groups = $this->buildVoucherGroups($request, $vouchers);

        $pdf = $renderer->render('documents.print.voucher-summary-pdf', [
            'type' => 'payment',
            'company' => $company,
            'party' => $party,
            'vouchers' => $vouchers,
            'total' => (float) $vouchers->sum('amount'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'search' => $searchLabel,
            'groups' => $groups,
            'template' => $company->defaultTemplateFor('voucher_summary'),
        ]);

        $filenameSuffix = $search !== '' ? '-'.\Illuminate\Support\Str::slug($searchLabel) : ($groups !== null ? '-grouped' : '');

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.\Illuminate\Support\Str::slug($party?->name ?: 'payment-summary').$filenameSuffix.'-payment-summary.pdf"',
        ]);
    }

    public function downloadPdf(PaymentVoucher $paymentVoucher, MpdfRenderer $renderer)
    {
        $paymentVoucher->loadMissing('bankAccount', 'bill.items', 'expense', 'counterAccount', 'lines.account');

        $pdf = $renderer->render('documents.print.voucher-pdf', [
            'voucher' => $paymentVoucher,
            'type' => 'payment',
            'company' => $paymentVoucher->company,
            'template' => $paymentVoucher->company->defaultTemplateFor('payment_voucher'),
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$paymentVoucher->voucher_number.'.pdf"',
        ]);
    }

    public function create(Request $request)
    {
        $company = Auth::user()->company;
        $suppliers = Supplier::orderBy('name')->get();
        $clients = Client::orderBy('name')->get();
        $employees = Employee::where('status', 'active')->orderBy('full_name')->get();

        // Arriving from the Owner Reimbursements "Settle" link: prefill the
        // voucher from the chosen (still-unpaid) expense, the same way
        // selecting a bill above already fills in its amount. Deliberately
        // NOT passed as 'voucher' — the form uses isset($voucher) to tell
        // create and edit apart (an edit posts to .update with a real,
        // persisted voucher's route key), so a prefill has to ride in its
        // own variable instead.
        $prefillExpense = $request->filled('expense_id')
            ? Expense::whereNull('bank_account_id')->whereNull('employee_id')->find($request->integer('expense_id'))
            : null;

        return view('user.payment-vouchers.form', [
            'prefillExpense' => $prefillExpense,
            'accounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'expenses' => Expense::whereNull('bank_account_id')->whereNull('employee_id')->latest('expense_date')->take(100)->get(),
            'suppliers' => $suppliers,
            'clients' => $clients,
            'employees' => $employees,
            'glAccounts' => $company->accounts()->where('is_active', true)->orderBy('code')->get(),
            'projects' => Project::orderBy('name')->get(),
            'suppliersData' => $suppliers->mapWithKeys(fn (Supplier $s) => [$s->id => [
                'name_ar' => $s->name_ar, 'name' => $s->name, 'vat_number' => $s->vat_number,
                'phone' => $s->phone, 'email' => $s->email, 'address' => $s->fullAddress(),
            ]]),
            'clientsData' => $clients->mapWithKeys(fn (Client $c) => [$c->id => [
                'name_ar' => $c->name_ar, 'name' => $c->name, 'vat_number' => $c->vat_number,
                'phone' => $c->phone, 'email' => $c->email, 'address' => $c->fullAddress(),
            ]]),
            'employeesData' => $employees->mapWithKeys(fn (Employee $e) => [$e->id => [
                'name_ar' => $e->full_name_ar, 'name' => $e->full_name, 'vat_number' => null,
                'phone' => $e->mobile, 'email' => $e->email, 'address' => $e->address,
            ]]),
        ]);
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        $data = $this->validated($request);
        $company = Auth::user()->company;

        $settlesOpening = $request->boolean('settles_opening_balance');
        if ($settlesOpening) {
            $party = $data['party_type'] === 'supplier' ? \App\Models\Supplier::find($data['supplier_id'] ?? 0) : null;
            $error = \App\Services\Accounting\OpeningBalanceSettlement::error($party, (float) $data['amount'], ! empty($data['bill_id']) || ! empty($data['expense_id']), ! empty($data['counter_account_id']));
            if ($error) {
                return back()->withErrors(['settles_opening_balance' => $error])->withInput();
            }
        }

        $isAdvance = $request->boolean('is_supplier_advance');
        if ($isAdvance) {
            if ($data['party_type'] !== 'supplier' || empty($data['supplier_id'])) {
                return back()->withErrors(['is_supplier_advance' => __('A supplier advance must be paid to a supplier.')])->withInput();
            }
            if (! empty($data['bill_id']) || ! empty($data['expense_id']) || ! empty($data['counter_account_id']) || $settlesOpening) {
                return back()->withErrors(['is_supplier_advance' => __('A supplier advance cannot also be linked to a bill or expense, settle an opening balance or use a custom account. Apply it to a bill afterwards from the bill page.')])->withInput();
            }
        }

        $isRefund = $request->boolean('is_customer_refund');
        if ($isRefund) {
            if ($data['party_type'] !== 'customer' || empty($data['client_id'])) {
                return back()->withErrors(['is_customer_refund' => __('A customer refund must be paid to a customer.')])->withInput();
            }
            if (! empty($data['bill_id']) || ! empty($data['expense_id']) || ! empty($data['counter_account_id']) || $settlesOpening || $isAdvance) {
                return back()->withErrors(['is_customer_refund' => __('A customer refund cannot also be linked to a bill or expense, settle an opening balance, be a supplier advance or use a custom account.')])->withInput();
            }
        }

        // Audit finding CASH-06: at/above the threshold, nothing here
        // happens yet — no bill payment, no WHT withholding, no GL
        // posting — until approvePending() explicitly runs it. Computed
        // before the transaction so the decision can't change partway
        // through creating the voucher row.
        $requiresApproval = $company->paymentVoucherRequiresApproval((float) $data['amount']);

        if (! empty($data['bill_id'])) {
            $this->assertWithinBillBalance(Bill::findOrFail($data['bill_id']), (float) $data['amount']);
        }

        $refundedDeposit = $this->refundedDeposit($data, $isRefund);
        if ($isRefund) {
            $refundedDeposit
                ? \App\Support\RefundLimit::assertDepositRefund($refundedDeposit, (float) $data['amount'])
                : \App\Support\RefundLimit::assertCustomerRefund(\App\Models\Client::find($data['client_id']), (float) $data['amount']);
        }

        if (! empty($data['expense_id'])) {
            $this->assertWithinExpenseBalance(Expense::findOrFail($data['expense_id']), (float) $data['amount']);
        }

        $voucher = DB::transaction(function () use ($data, $ledger, $company, $requiresApproval, $settlesOpening, $isAdvance, $isRefund, $refundedDeposit) {
            $voucher = PaymentVoucher::create([
                'bank_account_id' => $data['bank_account_id'],
                'project_id' => $data['project_id'] ?? null,
                'party_type' => $data['party_type'],
                'client_id' => $data['party_type'] === 'customer' ? $data['client_id'] : null,
                'supplier_id' => $data['party_type'] === 'supplier' ? $data['supplier_id'] : null,
                'employee_id' => $data['party_type'] === 'employee' ? $data['employee_id'] : null,
                'counter_account_id' => $data['counter_account_id'] ?? null,
                'expense_id' => $data['expense_id'] ?? null,
                'bill_id' => $data['bill_id'] ?? null,
                'bill_payment_id' => null,
                'settles_opening_balance' => $settlesOpening,
                'is_supplier_advance' => $isAdvance,
                'is_customer_refund' => $isRefund,
                'refunded_deposit_id' => $isRefund ? ($refundedDeposit?->id) : null,
                'created_by' => Auth::id(),
                'voucher_number' => $company->nextPaymentVoucherNumber(),
                'date' => $data['date'],
                'payee_name' => $data['payee_name'],
                'party_name_ar' => $data['party_name_ar'] ?? null,
                'party_vat_number' => $data['party_vat_number'] ?? null,
                'party_phone' => $data['party_phone'] ?? null,
                'party_email' => $data['party_email'] ?? null,
                'party_address' => $data['party_address'] ?? null,
                'amount' => $data['amount'],
                'wht_amount' => 0,
                'method' => $data['method'],
                'cheque_number' => $data['method'] === 'cheque' ? $data['cheque_number'] : null,
                'cheque_date' => $data['method'] === 'cheque' ? $data['cheque_date'] : null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'notes_ar' => $data['notes_ar'] ?? null,
                'status' => $requiresApproval ? 'pending_approval' : 'issued',
            ]);

            $voucher->lines()->createMany($data['lines'] ?? []);

            if ($requiresApproval) {
                AuditLog::record('payment_voucher.create_pending', $voucher, __('Submitted payment voucher :number for approval (amount :amount)', ['number' => $voucher->voucher_number, 'amount' => $voucher->amount]));
            } else {
                $this->settleBillAndPost($voucher, $ledger);
            }

            return $voucher;
        });

        $status = $requiresApproval
            ? __('This payment is :amount, at or above your approval threshold — it has been submitted for approval instead of posted.', ['amount' => $voucher->amount])
            : __('Payment voucher created.');

        return redirect()->route('app.payment-vouchers.show', $voucher)->with('status', $status);
    }

    /**
     * A payment voucher can no longer settle a bill for more than is still
     * owed on it. Bills had no such cap (invoice payments always did), so a
     * mistyped amount or a second payment on an already settled bill went
     * straight through and left the supplier owing money back. Withholding tax
     * that this payment will deduct counts toward the bill too, since it is
     * added to the bill's paid amount alongside the cash. Balance due already
     * reflects issued purchase returns. A genuine overpayment is a supplier
     * advance, which has its own switch on the voucher.
     *
     * @throws ValidationException
     */
    /**
     * The customer deposit a refund hands back, when one was chosen. It has to
     * belong to the refund's own customer and still be live; a deposit can only
     * be named on a customer refund.
     */
    private function refundedDeposit(array $data, bool $isRefund): ?\App\Models\ReceiptVoucher
    {
        if (empty($data['refunded_deposit_id'])) {
            return null;
        }

        $deposit = $isRefund && ! empty($data['client_id'])
            ? \App\Models\ReceiptVoucher::where('id', $data['refunded_deposit_id'])
                ->where('client_id', $data['client_id'])->where('is_customer_deposit', true)->where('status', 'issued')->first()
            : null;

        if (! $deposit) {
            throw ValidationException::withMessages(['refunded_deposit_id' => __('That deposit does not belong to this customer, or is not available.')]);
        }

        return $deposit;
    }

    private function assertWithinBillBalance(Bill $bill, float $amount): void
    {
        $whtNow = (float) $bill->wht_amount > 0 && ! $bill->wht_withheld ? (float) $bill->wht_amount : 0.0;
        $total = round($amount + $whtNow, 2);
        $balance = $bill->balanceDue();

        if ($total > $balance + 0.01) {
            throw ValidationException::withMessages(['amount' => __('This payment of :total is more than the :balance still due on bill :number. Lower the amount, or record the extra as a supplier advance.', [
                'total' => \App\Support\Money::format($total),
                'balance' => \App\Support\Money::format(max(0.0, $balance)),
                'number' => $bill->bill_number,
            ])]);
        }
    }

    /**
     * A voucher settling an accrued expense can't pay more than is still
     * owed on it, and a second voucher can't be raised once it is settled
     * — either would leave Accounts Payable with a phantom debit balance.
     * $ignoreVoucherId is the voucher being checked, which is already in
     * the table when this runs after it was created or while it is edited.
     */
    private function assertWithinExpenseBalance(Expense $expense, float $amount, ?int $ignoreVoucherId = null): void
    {
        $balance = $expense->remainingToPay($ignoreVoucherId);

        if (round($amount, 2) > $balance + 0.01) {
            throw ValidationException::withMessages(['amount' => __('This payment of :total is more than the :balance still due on expense :ref. Lower the amount, or pick the expense it really belongs to.', [
                'total' => \App\Support\Money::format($amount),
                'balance' => \App\Support\Money::format(max(0.0, $balance)),
                'ref' => $expense->vendor_name ?: '#'.$expense->id,
            ])]);
        }
    }

    /**
     * The side effects that used to happen unconditionally inside
     * store() — WHT withholding, the linked bill's own BillPayment, and
     * the GL posting itself. Shared with approvePending() so a
     * threshold-gated voucher gets exactly the same treatment once
     * approved as an immediate one gets today, just deferred.
     */
    public function settleBillAndPost(PaymentVoucher $voucher, LedgerPostingService $ledger): void
    {
        if ($voucher->expense_id) {
            $this->assertWithinExpenseBalance(Expense::findOrFail($voucher->expense_id), (float) $voucher->amount, $voucher->id);
        }

        if ($voucher->is_customer_refund && $voucher->client_id) {
            $voucher->refunded_deposit_id
                ? \App\Support\RefundLimit::assertDepositRefund(\App\Models\ReceiptVoucher::findOrFail($voucher->refunded_deposit_id), (float) $voucher->amount, $voucher->id)
                : \App\Support\RefundLimit::assertCustomerRefund(\App\Models\Client::find($voucher->client_id), (float) $voucher->amount, $voucher->id);
        }

        if ($voucher->bill_id && ! $voucher->bill_payment_id) {
            $bill = Bill::findOrFail($voucher->bill_id);

            $this->assertWithinBillBalance($bill, (float) $voucher->amount);

            // Withholding is applied once, on the first voucher paid
            // against a WHT-bearing bill — the tax due on the full bill
            // is deducted from the supplier's cash then, rather than
            // being prorated across installment payments.
            $whtAmount = 0.0;
            if ((float) $bill->wht_amount > 0 && ! $bill->wht_withheld) {
                $whtAmount = (float) $bill->wht_amount;
                $bill->wht_withheld = true;
            }

            $payment = $bill->billPayments()->create([
                'amount' => $voucher->amount + $whtAmount,
                'paid_at' => $voucher->date,
                'method' => $voucher->method,
                'reference' => $voucher->reference,
            ]);
            $bill->amount_paid = $bill->billPayments()->sum('amount');
            $bill->save();

            $voucher->bill_payment_id = $payment->id;
            $voucher->wht_amount = $whtAmount;
        }

        $voucher->status = 'issued';
        $voucher->save();

        $ledger->postPaymentVoucher($voucher->fresh(['bankAccount', 'counterAccount', 'bill', 'expense', 'lines']));
    }

    public function approvePending(PaymentVoucher $paymentVoucher, LedgerPostingService $ledger)
    {
        // This voucher only reached pending_approval because it crossed
        // the company's own approval threshold — approving it is the same
        // kind of senior sign-off as ExpenseController::approve() /
        // PurchaseOrderController::approve() already require, both gated
        // on this same 'approvals' permission. Without this, any user
        // with ordinary cash_banks module access could approve-and-post a
        // colleague's over-threshold voucher, defeating the threshold
        // entirely for this document type.
        abort_unless(Auth::user()->hasPermission('approvals'), 403);

        abort_unless($paymentVoucher->status === 'pending_approval', 404);

        // Audit finding SEC-06: the preparer of this voucher must not also
        // be its approver — see EnforcesApprovalSeparation.
        if ($this->approvalBlockedBySelfApproval($paymentVoucher->created_by, $paymentVoucher->company_id)) {
            return back()->withErrors(['approve' => __('You submitted this voucher — it must be approved by a different user.')]);
        }

        DB::transaction(function () use ($paymentVoucher, $ledger) {
            $this->settleBillAndPost($paymentVoucher, $ledger);
            $paymentVoucher->update(['approved_by' => Auth::id(), 'approved_at' => now()]);
        });

        AuditLog::record('payment_voucher.approve_pending', $paymentVoucher, __('Approved and posted payment voucher :number', ['number' => $paymentVoucher->voucher_number]));

        return redirect()->route('app.payment-vouchers.show', $paymentVoucher)->with('status', __('Payment voucher approved and posted.'));
    }

    public function rejectPending(Request $request, PaymentVoucher $paymentVoucher)
    {
        abort_unless(Auth::user()->hasPermission('approvals'), 403);

        abort_unless($paymentVoucher->status === 'pending_approval', 404);

        $data = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        $paymentVoucher->update([
            'status' => 'rejected', 'approved_by' => Auth::id(), 'approved_at' => now(),
            'rejection_reason' => $data['rejection_reason'] ?? null,
        ]);

        AuditLog::record('payment_voucher.reject_pending', $paymentVoucher, __('Rejected pending payment voucher :number', ['number' => $paymentVoucher->voucher_number]));

        return redirect()->route('app.payment-vouchers.show', $paymentVoucher)->with('status', __('Payment voucher rejected.'));
    }

    /** Tells a supplier what was paid: amount, date, method, reference, and the bills it settled. */
    public function emailAdvice(PaymentVoucher $paymentVoucher, \App\Services\CompanyMailService $mailService)
    {
        if ($paymentVoucher->status !== 'issued') {
            return back()->withErrors(['email' => __('Only an issued payment voucher can be advised to the supplier.')]);
        }

        $recipient = $paymentVoucher->supplier?->email ?: $paymentVoucher->party_email;
        if (! $recipient) {
            return back()->withErrors(['email' => __('There is no email address for this payee. Add one on the supplier record or the voucher first.')]);
        }

        $paymentVoucher->load('bill', 'billPaymentAllocations.bill', 'supplier', 'bankAccount');
        $mailService->applyFor($paymentVoucher->company);
        \Illuminate\Support\Facades\Mail::to($recipient)->send(new \App\Mail\PaymentAdviceMail($paymentVoucher));

        $paymentVoucher->update(['advice_emailed_at' => now(), 'advice_emailed_to' => $recipient]);
        \App\Models\AuditLog::record('payment_voucher.advice', $paymentVoucher, __('Emailed payment advice :number to :email', ['number' => $paymentVoucher->voucher_number, 'email' => $recipient]));

        return back()->with('status', __('Payment advice emailed to :email.', ['email' => $recipient]));
    }

    public function show(PaymentVoucher $paymentVoucher)
    {
        $paymentVoucher->load('bankAccount', 'expense', 'bill.items', 'client', 'supplier', 'counterAccount', 'project', 'attachments', 'lines.account');

        $template = $paymentVoucher->company->defaultTemplateFor('payment_voucher');

        return view('user.payment-vouchers.show', ['voucher' => $paymentVoucher, 'template' => $template]);
    }

    public function edit(PaymentVoucher $paymentVoucher)
    {
        if ($paymentVoucher->status === 'void') {
            return redirect()->route('app.payment-vouchers.show', $paymentVoucher)->with('status', __('A voided voucher cannot be edited.'));
        }

        if (in_array($paymentVoucher->status, ['pending_approval', 'rejected'], true)) {
            return redirect()->route('app.payment-vouchers.show', $paymentVoucher)->with('status', __('A voucher that is awaiting approval or was rejected cannot be edited.'));
        }

        $paymentVoucher->load('bill.items', 'expense', 'lines');

        $company = Auth::user()->company;
        $suppliers = Supplier::orderBy('name')->get();
        $clients = Client::orderBy('name')->get();
        $employees = Employee::where('status', 'active')->orderBy('full_name')->get();
        if ($paymentVoucher->employee && ! $employees->contains('id', $paymentVoucher->employee_id)) {
            $employees->push($paymentVoucher->employee);
        }

        $expenses = Expense::whereNull('bank_account_id')->whereNull('employee_id')->latest('expense_date')->take(100)->get();
        if ($paymentVoucher->expense && ! $expenses->contains('id', $paymentVoucher->expense_id)) {
            $expenses->push($paymentVoucher->expense);
        }

        return view('user.payment-vouchers.form', [
            'voucher' => $paymentVoucher,
            'accounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'expenses' => $expenses,
            'suppliers' => $suppliers,
            'clients' => $clients,
            'employees' => $employees,
            'glAccounts' => $company->accounts()->where('is_active', true)->orderBy('code')->get(),
            'projects' => Project::orderBy('name')->get(),
            'suppliersData' => $suppliers->mapWithKeys(fn (Supplier $s) => [$s->id => [
                'name_ar' => $s->name_ar, 'name' => $s->name, 'vat_number' => $s->vat_number,
                'phone' => $s->phone, 'email' => $s->email, 'address' => $s->fullAddress(),
            ]]),
            'clientsData' => $clients->mapWithKeys(fn (Client $c) => [$c->id => [
                'name_ar' => $c->name_ar, 'name' => $c->name, 'vat_number' => $c->vat_number,
                'phone' => $c->phone, 'email' => $c->email, 'address' => $c->fullAddress(),
            ]]),
            'employeesData' => $employees->mapWithKeys(fn (Employee $e) => [$e->id => [
                'name_ar' => $e->full_name_ar, 'name' => $e->full_name, 'vat_number' => null,
                'phone' => $e->mobile, 'email' => $e->email, 'address' => $e->address,
            ]]),
            // The bill this voucher is already linked to may no longer be
            // "outstanding" (this very voucher's payment may have fully
            // settled it) and so would be missing from the fetched
            // outstanding-bills list — pass it separately so the dropdown
            // always keeps the currently linked bill selectable.
            'currentBill' => $paymentVoucher->bill ? [
                'id' => $paymentVoucher->bill->id,
                'bill_number' => $paymentVoucher->bill->bill_number,
                'date' => $paymentVoucher->bill->bill_date->format('Y-m-d'),
                'total' => number_format((float) $paymentVoucher->bill->total, 2),
                'balance' => number_format($paymentVoucher->bill->balanceDue(), 2),
                'project_id' => $paymentVoucher->bill->project_id,
                'items' => $paymentVoucher->bill->items->map(fn ($line) => [
                    'description' => $line->description,
                    'quantity' => rtrim(rtrim(number_format((float) $line->quantity, 2), '0'), '.'),
                ])->values(),
            ] : null,
        ]);
    }

    public function update(Request $request, PaymentVoucher $paymentVoucher, LedgerPostingService $ledger)
    {
        if ($paymentVoucher->status === 'void') {
            return back()->with('status', __('A voided voucher cannot be edited.'));
        }

        if (in_array($paymentVoucher->status, ['pending_approval', 'rejected'], true)) {
            return back()->with('status', __('A voucher that is awaiting approval or was rejected cannot be edited.'));
        }

        if ($paymentVoucher->cheque_cleared_at) {
            return back()->with('status', __('This cheque has already cleared — it cannot be edited. Post a manual journal entry for a correction instead.'));
        }

        $data = $this->validated($request);

        if (\App\Support\ReconciledGuard::changed($paymentVoucher, $data, ['amount', 'date', 'bank_account_id']) && ($reconciled = \App\Support\ReconciledGuard::error('payment_voucher', $paymentVoucher->id))) {
            return back()->withErrors(['voucher' => $reconciled])->withInput();
        }

        // An advance can't be edited down below what bills have already claimed
        // or the supplier has paid back — that money is no longer there to hold.
        if ($paymentVoucher->is_supplier_advance) {
            $used = (float) $paymentVoucher->billPaymentAllocations()->sum('amount') + $paymentVoucher->advanceRefunded();
            if ((float) $data['amount'] + 0.004 < $used) {
                return back()->withErrors(['amount' => __('This advance has already been linked to bills or paid back, :used in all, so it cannot be lowered below that.', ['used' => \App\Support\Money::format($used)])])->withInput();
            }
        }

        DB::transaction(function () use ($data, $paymentVoucher, $ledger) {
            // Undo the previous bill linkage's side effects, mirroring
            // void() — the bill's amount_paid/wht_withheld must reflect
            // whatever the voucher ends up looking like after this edit,
            // not what it looked like when it was first created.
            if ($paymentVoucher->bill_payment_id && $paymentVoucher->bill) {
                $oldBill = $paymentVoucher->bill;
                $oldBill->billPayments()->where('id', $paymentVoucher->bill_payment_id)->delete();
                $oldBill->amount_paid = $oldBill->billPayments()->sum('amount');

                if ((float) $paymentVoucher->wht_amount > 0) {
                    $oldBill->wht_withheld = false;
                }

                $oldBill->save();
            }

            // Rebuild the ledger posting from scratch rather than adjusting
            // it in place — postPaymentVoucher() derives every line from
            // the voucher's current state, so deleting the old entry first
            // is the only way to avoid double-posting or stale amounts.
            $ledger->deletePosting($paymentVoucher->company, 'payment_voucher', $paymentVoucher->id);

            // The old entry is gone, so the ledger now shows the credit as it
            // stood before this voucher — the edited amount is checked against it.
            $refundedDeposit = $this->refundedDeposit($data, (bool) $paymentVoucher->is_customer_refund);
            if ($paymentVoucher->is_customer_refund && ! empty($data['client_id'])) {
                $refundedDeposit
                    ? \App\Support\RefundLimit::assertDepositRefund($refundedDeposit, (float) $data['amount'], $paymentVoucher->id)
                    : \App\Support\RefundLimit::assertCustomerRefund(\App\Models\Client::find($data['client_id']), (float) $data['amount'], $paymentVoucher->id);
            }

            $billPaymentId = null;
            $whtAmount = 0.0;

            if (! empty($data['expense_id'])) {
                $this->assertWithinExpenseBalance(Expense::findOrFail($data['expense_id']), (float) $data['amount'], $paymentVoucher->id);
            }

            if (! empty($data['bill_id'])) {
                $bill = Bill::findOrFail($data['bill_id']);

                $this->assertWithinBillBalance($bill, (float) $data['amount']);

                if ((float) $bill->wht_amount > 0 && ! $bill->wht_withheld) {
                    $whtAmount = (float) $bill->wht_amount;
                    $bill->wht_withheld = true;
                }

                $payment = $bill->billPayments()->create([
                    'amount' => $data['amount'] + $whtAmount,
                    'paid_at' => $data['date'],
                    'method' => $data['method'],
                    'reference' => $data['reference'] ?? null,
                ]);
                $bill->amount_paid = $bill->billPayments()->sum('amount');
                $bill->save();
                $billPaymentId = $payment->id;
            }

            $paymentVoucher->update([
                'bank_account_id' => $data['bank_account_id'],
                'project_id' => $data['project_id'] ?? null,
                'party_type' => $data['party_type'],
                'client_id' => $data['party_type'] === 'customer' ? $data['client_id'] : null,
                'supplier_id' => $data['party_type'] === 'supplier' ? $data['supplier_id'] : null,
                'employee_id' => $data['party_type'] === 'employee' ? $data['employee_id'] : null,
                'counter_account_id' => $data['counter_account_id'] ?? null,
                'expense_id' => $data['expense_id'] ?? null,
                'bill_id' => $data['bill_id'] ?? null,
                'refunded_deposit_id' => $paymentVoucher->is_customer_refund ? $refundedDeposit?->id : null,
                'bill_payment_id' => $billPaymentId,
                'date' => $data['date'],
                'payee_name' => $data['payee_name'],
                'party_name_ar' => $data['party_name_ar'] ?? null,
                'party_vat_number' => $data['party_vat_number'] ?? null,
                'party_phone' => $data['party_phone'] ?? null,
                'party_email' => $data['party_email'] ?? null,
                'party_address' => $data['party_address'] ?? null,
                'amount' => $data['amount'],
                'wht_amount' => $whtAmount,
                'method' => $data['method'],
                'cheque_number' => $data['method'] === 'cheque' ? $data['cheque_number'] : null,
                'cheque_date' => $data['method'] === 'cheque' ? $data['cheque_date'] : null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'notes_ar' => $data['notes_ar'] ?? null,
            ]);

            // Rebuilt from scratch rather than diffed in place — same
            // reasoning as deletePosting() above: the simplest way to
            // guarantee no stale or duplicated line survives an edit.
            $paymentVoucher->lines()->delete();
            $paymentVoucher->lines()->createMany($data['lines'] ?? []);

            $ledger->postPaymentVoucher($paymentVoucher->fresh(['bankAccount', 'counterAccount', 'bill', 'expense', 'lines']));
        });

        return redirect()->route('app.payment-vouchers.show', $paymentVoucher)->with('status', __('Payment voucher updated.'));
    }

    public function destroy(PaymentVoucher $paymentVoucher)
    {
        if (! in_array($paymentVoucher->status, ['void', 'rejected'], true)) {
            return back()->with('status', __('Void this voucher first so its ledger entries and any linked bill payment are safely reversed, then delete it.'));
        }

        // This voucher only ever soft-deletes (SoftDeletes trait), so the
        // payment_vouchers.id -> subcontract_payments.payment_voucher_id
        // foreign key's nullOnDelete() never actually fires — the row
        // isn't removed, just hidden. Left alone, any subcontract payment
        // still pointing at it keeps a dangling, unresolvable reference
        // (its paymentVoucher relation silently returns null while
        // payment_voucher_id stays set), which crashed the subcontract's
        // show page reading ->voucher_number off that null relation.
        SubcontractPayment::where('payment_voucher_id', $paymentVoucher->id)->update(['payment_voucher_id' => null]);

        $paymentVoucher->delete();

        return redirect()->route('app.payment-vouchers.index')->with('status', __('Payment voucher deleted.'));
    }

    public function void(PaymentVoucher $paymentVoucher, LedgerPostingService $ledger)
    {
        if ($paymentVoucher->status === 'void') {
            return back();
        }

        if ($paymentVoucher->cheque_cleared_at) {
            return back()->with('status', __('This cheque has already cleared and moved real money out of the holding account — voiding it now would leave that reclass entry orphaned. Post a manual journal entry for a correction instead.'));
        }

        if ($paymentVoucher->is_supplier_advance && $paymentVoucher->advanceRefunded() > 0) {
            return back()->with('status', __('Part of this advance has already been paid back by the supplier — void those refunds first.'));
        }

        if ($reconciled = \App\Support\ReconciledGuard::error('payment_voucher', $paymentVoucher->id)) {
            return back()->withErrors(['voucher' => $reconciled]);
        }

        \App\Support\ReconciledGuard::release('payment_voucher', $paymentVoucher->id);

        DB::transaction(function () use ($paymentVoucher, $ledger) {
            if ($paymentVoucher->bill_payment_id && $paymentVoucher->bill) {
                $bill = $paymentVoucher->bill;
                $bill->billPayments()->where('id', $paymentVoucher->bill_payment_id)->delete();
                $bill->amount_paid = $bill->billPayments()->sum('amount');

                if ((float) $paymentVoucher->wht_amount > 0) {
                    $bill->wht_withheld = false;
                }

                $bill->save();
            }

            $paymentVoucher->update(['status' => 'void']);

            $ledger->reverse($paymentVoucher->company, 'payment_voucher', $paymentVoucher->id, __('Payment voucher :number voided', ['number' => $paymentVoucher->voucher_number]));
        });

        return back()->with('status', __('Payment voucher voided.'));
    }

    /**
     * The cheque we wrote actually clearing the bank — moves it out of
     * "Cheques Issued (Outstanding)" and out of the bank account it
     * clears against. Accounts Payable isn't touched again here; it was
     * already relieved when the cheque was issued.
     */
    public function markChequeCleared(Request $request, PaymentVoucher $paymentVoucher, LedgerPostingService $ledger)
    {
        abort_unless($paymentVoucher->method === 'cheque', 404);

        if ($paymentVoucher->status !== 'issued') {
            return back()->with('status', __('Only an issued voucher can be marked cleared.'));
        }

        if ($paymentVoucher->cheque_cleared_at) {
            return back()->with('status', __('This cheque has already been marked cleared.'));
        }

        $data = $request->validate(['cheque_cleared_at' => ['required', 'date']]);

        DB::transaction(function () use ($paymentVoucher, $data, $ledger) {
            $paymentVoucher->update(['cheque_cleared_at' => $data['cheque_cleared_at']]);
            $ledger->postPaymentVoucherChequeClearance($paymentVoucher->fresh('bankAccount'));
        });

        return back()->with('status', __('Cheque marked as cleared.'));
    }

    public function storeAttachment(Request $request, PaymentVoucher $paymentVoucher)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($paymentVoucher->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');

        $paymentVoucher->attachments()->create([
            'company_id' => $paymentVoucher->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('payment-voucher-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(PaymentVoucher $paymentVoucher, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === PaymentVoucher::class && $attachment->attachable_id === $paymentVoucher->id, 404);

        if ($paymentVoucher->status === 'issued' && \App\Support\RecordRetentionPolicy::isWithinRetentionWindow($paymentVoucher->date)) {
            return back()->withErrors(['attachment' => __('This payment voucher is within the :years-year record retention period required by Saudi VAT law — its attachments cannot be removed.', ['years' => \App\Support\RecordRetentionPolicy::RETENTION_YEARS])]);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'party_type' => ['required', 'in:manual,customer,supplier,employee'],
            'client_id' => ['nullable', 'required_if:party_type,customer', Rule::exists('clients', 'id')->where('company_id', $companyId)],
            'supplier_id' => ['nullable', 'required_if:party_type,supplier', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'employee_id' => ['nullable', 'required_if:party_type,employee', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'counter_account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'refunded_deposit_id' => ['nullable', Rule::exists('receipt_vouchers', 'id')->where('company_id', $companyId)],
            'expense_id' => ['nullable', Rule::exists('expenses', 'id')->where('company_id', $companyId), function ($attribute, $value, $fail) use ($companyId, $request) {
                // Only an accrued expense is still owed. One recorded against a
                // bank or cash account, or against an employee's advance, was
                // paid the moment it was posted — a voucher on top would pay
                // it a second time.
                // A voucher already raised against such an expense (before this
                // check existed) can still be edited without touching that link.
                $editing = $request->route('paymentVoucher');
                if ($editing instanceof PaymentVoucher && (int) $editing->expense_id === (int) $value) {
                    return;
                }

                if ($value && Expense::where('company_id', $companyId)->whereKey($value)->where(fn ($q) => $q->whereNotNull('bank_account_id')->orWhereNotNull('employee_id'))->exists()) {
                    $fail(__('This expense was already paid when it was recorded (from a bank or cash account, or an employee advance), so a payment voucher cannot settle it again.'));
                }
            }],
            // Audit finding GL-05: a PaymentVoucher has no currency of its
            // own — ->amount is always a base-currency figure, matching
            // exactly what postPaymentVoucher() posts to the GL with no
            // conversion. settleBillAndPost() below increments the
            // linked bill's amount_paid by that same base-currency
            // number directly, which is only correct when the bill is
            // ALSO in the base currency — a foreign-currency bill's
            // amount_paid (compared against its own foreign-currency
            // total) would otherwise be silently polluted with a number
            // in the wrong currency entirely. Rejected here, the same way
            // ZatcaSyncService already restricts e-invoicing sync to
            // base-currency documents only, rather than guessing at a
            // conversion.
            'bill_id' => ['nullable', Rule::exists('bills', 'id')->where('company_id', $companyId), function ($attribute, $value, $fail) use ($companyId) {
                if (! $value) {
                    return;
                }
                $bill = Bill::where('company_id', $companyId)->find($value);
                if ($bill && $bill->currency !== Auth::user()->company->currency) {
                    $fail(__('This bill is in a foreign currency (:currency) — payment vouchers can only settle bills in your base currency. Open the bill and use Record payment there, where you can enter the rate it was paid at.', ['currency' => $bill->currency]));
                }
            }],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'date' => ['required', 'date'],
            'payee_name' => ['required', 'string', 'max:255'],
            'party_name_ar' => ['nullable', 'string', 'max:255'],
            'party_vat_number' => ['nullable', 'string', 'max:32'],
            'party_phone' => ['nullable', 'string', 'max:30'],
            'party_email' => ['nullable', 'email', 'max:255'],
            'party_address' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', 'in:cash,bank_transfer,card,cheque'],
            'cheque_number' => ['nullable', 'required_if:method,cheque', 'string', 'max:50'],
            'cheque_date' => ['nullable', 'required_if:method,cheque', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'notes_ar' => ['nullable', 'string', 'max:2000'],
            // Extra entries riding along in the same bank transaction as
            // the main payment above (e.g. the bank's own service charge
            // and VAT on it) — see PaymentVoucher::lines()/totalAmount().
            'lines' => ['nullable', 'array'],
            'lines.*.account_id' => ['required_with:lines', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'lines.*.amount' => ['required_with:lines', 'numeric', 'min:0.01'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);
    }
}
