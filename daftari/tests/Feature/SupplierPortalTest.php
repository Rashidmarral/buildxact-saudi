<?php

namespace Tests\Feature;

use App\Mail\SupplierPortalLoginMail;
use App\Models\Bill;
use App\Models\Company;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\SupplierPortalLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SupplierPortalTest extends TestCase
{
    use RefreshDatabase;

    private function company(bool $enabled = true): Company
    {
        return Company::create(['name' => 'Buyer Co', 'slug' => 'b-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'supplier_portal_enabled' => $enabled]);
    }

    private function supplier(Company $c, string $email = 's@example.com', string $name = 'Sup'): Supplier
    {
        return Supplier::create(['company_id' => $c->id, 'name' => $name, 'email' => $email]);
    }

    private function bill(Company $c, Supplier $s, string $no, float $total, float $paid = 0, string $status = 'posted'): Bill
    {
        return Bill::create(['company_id' => $c->id, 'supplier_id' => $s->id, 'bill_number' => $no, 'status' => $status, 'bill_date' => now()->subDays(40), 'due_date' => now()->subDays(10), 'subtotal' => $total, 'total' => $total, 'amount_paid' => $paid, 'currency' => 'SAR', 'vat_total' => 0, 'discount_total' => 0, 'discount_type' => 'fixed', 'discount_value' => 0]);
    }

    private function signIn(Supplier $s): void
    {
        $token = SupplierPortalLogin::issueFor($s);
        $this->get(route('supplier-portal.authenticate', $token))->assertRedirect(route('supplier-portal.dashboard'));
    }

    public function test_login_link_only_goes_to_suppliers_of_companies_with_the_portal_on(): void
    {
        Mail::fake();
        $on = $this->supplier($this->company(true), 'on@example.com');
        $this->supplier($this->company(false), 'off@example.com');

        $this->post(route('supplier-portal.login.send'), ['email' => 'on@example.com'])->assertSessionHas('status');
        $this->post(route('supplier-portal.login.send'), ['email' => 'off@example.com'])->assertSessionHas('status');

        Mail::assertQueued(SupplierPortalLoginMail::class, 1);
        Mail::assertQueued(SupplierPortalLoginMail::class, fn ($m) => $m->hasTo('on@example.com'));
    }

    public function test_dashboard_shows_only_this_suppliers_posted_bills_and_balances(): void
    {
        $company = $this->company();
        $mine = $this->supplier($company, 'mine@example.com', 'Mine');
        $other = $this->supplier($company, 'other@example.com', 'Other');
        $this->bill($company, $mine, 'BILL-A', 300, 100);
        $this->bill($company, $mine, 'BILL-DRAFT', 999, 0, 'draft');
        $this->bill($company, $other, 'BILL-SECRET', 777);

        $this->signIn($mine);
        $this->get(route('supplier-portal.dashboard'))->assertOk()->assertSee('200.00')->assertDontSee('999')->assertDontSee('BILL-SECRET');
        $this->get(route('supplier-portal.bills'))->assertOk()->assertSee('BILL-A')->assertDontSee('BILL-DRAFT')->assertDontSee('BILL-SECRET')->assertSee('Overdue');
    }

    public function test_payments_page_lists_only_issued_vouchers_to_this_supplier(): void
    {
        $company = $this->company();
        $mine = $this->supplier($company, 'mine@example.com');
        $other = $this->supplier($company, 'other@example.com', 'Other');
        $bank = \App\Models\BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0]);
        foreach ([[$mine, 'PV-MINE', 'issued'], [$mine, 'PV-VOID', 'void'], [$other, 'PV-OTHER', 'issued']] as [$s, $no, $status]) {
            PaymentVoucher::create(['company_id' => $company->id, 'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $s->id, 'payee_name' => 'P', 'voucher_number' => $no, 'date' => now(), 'amount' => 50, 'method' => 'bank_transfer', 'status' => $status]);
        }

        $this->signIn($mine);
        $this->get(route('supplier-portal.payments'))->assertOk()->assertSee('PV-MINE')->assertDontSee('PV-VOID')->assertDontSee('PV-OTHER');
    }

    public function test_disabling_the_portal_ends_existing_sessions_and_blocks_new_links(): void
    {
        $company = $this->company();
        $s = $this->supplier($company);
        $this->signIn($s);
        $this->get(route('supplier-portal.dashboard'))->assertOk();

        $company->update(['supplier_portal_enabled' => false]);
        $this->get(route('supplier-portal.dashboard'))->assertRedirect(route('supplier-portal.login'));

        $token = SupplierPortalLogin::issueFor($s);
        $this->get(route('supplier-portal.authenticate', $token))->assertRedirect(route('supplier-portal.login'));
    }

    public function test_token_is_single_use_and_portal_requires_login(): void
    {
        $s = $this->supplier($this->company());
        $token = SupplierPortalLogin::issueFor($s);
        $this->get(route('supplier-portal.authenticate', $token))->assertRedirect(route('supplier-portal.dashboard'));
        $this->flushSession();
        $this->get(route('supplier-portal.authenticate', $token))->assertRedirect(route('supplier-portal.login'));
        $this->get(route('supplier-portal.bills'))->assertRedirect(route('supplier-portal.login'));
    }
}
