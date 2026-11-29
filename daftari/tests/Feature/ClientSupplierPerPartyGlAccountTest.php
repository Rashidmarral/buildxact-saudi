<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Fix the Accounts Payable/Receivable Architecture... Update the
 * Customer and Supplier creation logic. When a new Customer/Supplier is
 * created, the system must automatically generate a sub-account in the
 * Chart of Accounts (e.g. 1200-001 Customer Name, 2000-001 Supplier
 * Name). Update the Invoice, Bill, and Payment Voucher models to post to
 * the specific sub-account" — every invoice/bill used to post to the one
 * shared "1200 Accounts Receivable"/"2000 Accounts Payable" account
 * regardless of which customer/supplier it was for, so the Chart of
 * Accounts/General Ledger couldn't be drilled into per party (the Aged
 * Receivables/Payables and Account Statement reports were already
 * correct — they're built from Invoice/Bill::balanceDue() directly, not
 * the GL — so this is purely about the Chart of Accounts/General Ledger
 * view). Mirrors BankAccountPerBankGlAccountTest's shape exactly, one
 * level up: Client::glAccount()/Supplier::glAccount() instead of
 * BankAccount::glAccount().
 */
class ClientSupplierPerPartyGlAccountTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeClient(Company $company, string $name): Client
    {
        return Client::create(['company_id' => $company->id, 'name' => $name]);
    }

    private function makeSupplier(Company $company, string $name): Supplier
    {
        return Supplier::create(['company_id' => $company->id, 'name' => $name]);
    }

    private function makeInvoice(Company $company, Client $client, float $subtotal = 1000, float $vat = 150): Invoice
    {
        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'issue_date' => now(), 'status' => 'sent', 'currency' => 'SAR',
            'subtotal' => $subtotal, 'vat_total' => $vat, 'total' => $subtotal + $vat,
        ]);
    }

    private function makeBill(Company $company, Supplier $supplier, float $subtotal = 1000, float $vat = 150): Bill
    {
        return Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-'.uniqid(),
            'bill_date' => now(), 'status' => 'posted', 'currency' => 'SAR',
            'subtotal' => $subtotal, 'vat_total' => $vat, 'total' => $subtotal + $vat,
        ]);
    }

    public function test_creating_a_client_gives_it_its_own_dedicated_ar_sub_account_lazily(): void
    {
        $company = $this->makeCompany();
        $client = $this->makeClient($company, 'Acme Corp');
        $this->assertNull($client->account_id);
        $ar = AccountMapping::resolve($company->id, 'ACCOUNTS_RECEIVABLE');

        $account = $client->glAccount();

        $this->assertNotNull($account->id);
        $this->assertSame($account->id, $client->fresh()->account_id);
        $this->assertSame('Acme Corp', $account->name);
        $this->assertSame($ar->id, $account->parent_account_id);
        $this->assertSame($ar->category, $account->category);
        $this->assertSame($ar->code.'-001', $account->code);
        // Idempotent: calling it again returns the same account, doesn't
        // allocate a second code.
        $this->assertSame($account->id, $client->glAccount()->id);
    }

    public function test_creating_a_supplier_gives_it_its_own_dedicated_ap_sub_account(): void
    {
        $company = $this->makeCompany();
        $supplier = $this->makeSupplier($company, 'Al Jeul Building Materials');
        $ap = AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');

        $account = $supplier->glAccount();

        $this->assertSame($ap->id, $account->parent_account_id);
        $this->assertSame($ap->code.'-001', $account->code);
        $this->assertSame('liability', $account->type);
        $this->assertSame('credit', $account->normal_balance);
    }

    public function test_two_clients_in_the_same_company_get_two_different_sub_account_codes(): void
    {
        $company = $this->makeCompany();
        $acme = $this->makeClient($company, 'Acme Corp');
        $beta = $this->makeClient($company, 'Beta LLC');

        $acmeAccount = $acme->glAccount();
        $betaAccount = $beta->glAccount();

        $this->assertNotSame($acmeAccount->code, $betaAccount->code);
        $ar = AccountMapping::resolve($company->id, 'ACCOUNTS_RECEIVABLE');
        $this->assertSame($ar->code.'-001', $acmeAccount->code);
        $this->assertSame($ar->code.'-002', $betaAccount->code);
    }

    public function test_an_invoice_posts_to_its_clients_own_sub_account_not_the_shared_ar(): void
    {
        $company = $this->makeCompany();
        $client = $this->makeClient($company, 'Acme Corp');
        $invoice = $this->makeInvoice($company, $client);
        $sharedAr = AccountMapping::resolve($company->id, 'ACCOUNTS_RECEIVABLE');

        $entry = app(LedgerPostingService::class)->postInvoiceIssued($invoice);

        $clientAccount = $client->fresh()->account;
        $this->assertNotNull($clientAccount);
        $this->assertNotSame($sharedAr->id, $clientAccount->id);
        $this->assertEqualsWithDelta(1150, $entry->lines->where('account_id', $clientAccount->id)->sum('debit'), 0.01);
        $this->assertEqualsWithDelta(0, $entry->lines->where('account_id', $sharedAr->id)->sum('debit'), 0.01);
    }

    public function test_two_invoices_for_the_same_client_both_land_on_its_one_sub_account(): void
    {
        $company = $this->makeCompany();
        $client = $this->makeClient($company, 'Acme Corp');
        $ledger = app(LedgerPostingService::class);

        $ledger->postInvoiceIssued($this->makeInvoice($company, $client, 1000, 150));
        $ledger->postInvoiceIssued($this->makeInvoice($company, $client, 2000, 300));

        $clientAccount = $client->fresh()->account;
        $this->assertEqualsWithDelta(3450, $clientAccount->journalEntryLines()->sum('debit'), 0.01);
    }

    public function test_an_invoice_payment_relieves_the_clients_own_sub_account(): void
    {
        $company = $this->makeCompany();
        $client = $this->makeClient($company, 'Acme Corp');
        $invoice = $this->makeInvoice($company, $client, 1000, 150);
        $ledger = app(LedgerPostingService::class);
        $ledger->postInvoiceIssued($invoice);
        $clientAccount = $client->fresh()->account;

        $payment = InvoicePayment::create([
            'invoice_id' => $invoice->id, 'amount' => 1150, 'paid_at' => now(), 'method' => 'cash',
        ]);
        $ledger->postInvoicePayment($payment);

        $this->assertEqualsWithDelta(0, $clientAccount->fresh()->journalEntryLines()->sum('credit') - $clientAccount->fresh()->journalEntryLines()->sum('debit'), 0.01);
    }

    public function test_a_credit_note_relieves_the_clients_own_sub_account(): void
    {
        $company = $this->makeCompany();
        $client = $this->makeClient($company, 'Acme Corp');
        $invoice = $this->makeInvoice($company, $client, 1000, 150);
        app(LedgerPostingService::class)->postInvoiceIssued($invoice);
        $clientAccount = $client->fresh()->account;

        $creditNote = CreditNote::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_id' => $invoice->id,
            'credit_note_number' => 'CN-'.uniqid(), 'issue_date' => now(), 'status' => 'issued', 'currency' => 'SAR',
            'subtotal' => 200, 'vat_total' => 30, 'total' => 230,
        ]);

        $entry = app(LedgerPostingService::class)->postCreditNote($creditNote);

        $this->assertEqualsWithDelta(230, $entry->lines->where('account_id', $clientAccount->id)->sum('credit'), 0.01);
    }

    public function test_a_bill_posts_to_its_suppliers_own_sub_account_not_the_shared_ap(): void
    {
        $company = $this->makeCompany();
        $supplier = $this->makeSupplier($company, 'Al Jeul Building Materials');
        $bill = $this->makeBill($company, $supplier);
        $sharedAp = AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');

        $entry = app(LedgerPostingService::class)->postBillPosted($bill);

        $supplierAccount = $supplier->fresh()->account;
        $this->assertNotNull($supplierAccount);
        $this->assertNotSame($sharedAp->id, $supplierAccount->id);
        $this->assertEqualsWithDelta(1150, $entry->lines->where('account_id', $supplierAccount->id)->sum('credit'), 0.01);
        $this->assertEqualsWithDelta(0, $entry->lines->where('account_id', $sharedAp->id)->sum('credit'), 0.01);
    }

    public function test_a_bill_payment_relieves_the_suppliers_own_sub_account(): void
    {
        $company = $this->makeCompany();
        $supplier = $this->makeSupplier($company, 'Al Jeul Building Materials');
        $bill = $this->makeBill($company, $supplier, 1000, 150);
        $ledger = app(LedgerPostingService::class);
        $ledger->postBillPosted($bill);
        $supplierAccount = $supplier->fresh()->account;

        $payment = BillPayment::create(['bill_id' => $bill->id, 'amount' => 1150, 'paid_at' => now(), 'method' => 'cash']);
        $ledger->postBillPayment($payment);

        $this->assertEqualsWithDelta(0, $supplierAccount->fresh()->journalEntryLines()->sum('credit') - $supplierAccount->fresh()->journalEntryLines()->sum('debit'), 0.01);
    }

    public function test_a_payment_voucher_linked_to_a_bill_settles_that_suppliers_own_sub_account(): void
    {
        $company = $this->makeCompany();
        $supplier = $this->makeSupplier($company, 'Al Jeul Building Materials');
        $bill = $this->makeBill($company, $supplier, 1000, 150);
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $ledger = app(LedgerPostingService::class);
        $ledger->postBillPosted($bill);
        $supplierAccount = $supplier->fresh()->account;

        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id, 'bill_id' => $bill->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id,
            'voucher_number' => 'PV-'.uniqid(), 'date' => now(), 'payee_name' => $supplier->name,
            'amount' => 1150, 'method' => 'cash', 'status' => 'issued',
        ]);

        $entry = $ledger->postPaymentVoucher($voucher);

        $this->assertEqualsWithDelta(1150, $entry->lines->where('account_id', $supplierAccount->id)->sum('debit'), 0.01);
        $this->assertEqualsWithDelta(0, $supplierAccount->fresh()->journalEntryLines()->sum('credit') - $supplierAccount->fresh()->journalEntryLines()->sum('debit'), 0.01);
    }

    public function test_an_expense_settled_payment_voucher_still_uses_the_shared_ap_account(): void
    {
        // Expense has no formal Supplier record (just a free-text
        // vendor_name), so there's no sub-account to resolve one from —
        // this must keep working exactly as before.
        $company = $this->makeCompany();
        $expense = Expense::create([
            'company_id' => $company->id, 'vendor_name' => 'Unrelated unpaid bill',
            'amount' => 500, 'gross_amount' => 500, 'vat_amount' => 0, 'tax_category' => 'zero_rated',
            'expense_date' => now()->toDateString(), 'status' => 'approved',
        ]);
        $sharedAp = AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id, 'expense_id' => $expense->id, 'party_type' => 'manual',
            'voucher_number' => 'PV-'.uniqid(), 'date' => now(), 'payee_name' => 'Vendor', 'amount' => 500,
            'method' => 'cash', 'status' => 'issued',
        ]);

        $entry = app(LedgerPostingService::class)->postPaymentVoucher($voucher);

        $this->assertEqualsWithDelta(500, $entry->lines->where('account_id', $sharedAp->id)->sum('debit'), 0.01);
    }
}
