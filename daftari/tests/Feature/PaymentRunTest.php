<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentRunTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Run Co.', 'slug' => 'run-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup Co', 'type' => 'company']);

        return [$company, $owner, $bank, $supplier];
    }

    private function bill(Company $company, Supplier $supplier, string $number, float $total, int $dueInDays, array $over = []): Bill
    {
        return Bill::create(array_merge([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $number,
            'bill_date' => now()->subDays(20)->toDateString(), 'due_date' => now()->addDays($dueInDays)->toDateString(),
            'status' => 'posted', 'currency' => 'SAR', 'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => 0,
        ], $over));
    }

    public function test_run_pays_each_selected_bill_with_its_own_voucher_and_entry(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $a = $this->bill($company, $supplier, 'B-A', 500, -3);
        $b = $this->bill($company, $supplier, 'B-B', 300, 5);
        $c = $this->bill($company, $supplier, 'B-C', 100, 5);

        $this->actingAs($owner)->post(route('app.payment-runs.store'), [
            'bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'method' => 'bank_transfer', 'bills' => [$a->id, $b->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(2, PaymentVoucher::count());
        $this->assertSame(2, JournalEntry::where('source_type', 'payment_voucher')->count());
        $this->assertSame(0.0, $a->fresh()->balanceDue());
        $this->assertSame(0.0, $b->fresh()->balanceDue());
        $this->assertSame(100.0, $c->fresh()->balanceDue());
    }

    public function test_listing_respects_the_due_window_and_hides_settled_bills(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $this->bill($company, $supplier, 'B-NEAR', 500, 3);
        $this->bill($company, $supplier, 'B-FAR', 500, 40);
        $this->bill($company, $supplier, 'B-PAID', 500, 3, ['amount_paid' => 500]);

        $this->actingAs($owner)->get(route('app.payment-runs.index'))->assertOk()->assertSee('B-NEAR')->assertDontSee('B-FAR')->assertDontSee('B-PAID');
        $this->get(route('app.payment-runs.index', ['within' => 60]))->assertSee('B-FAR');
    }

    public function test_running_twice_does_not_double_pay(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $a = $this->bill($company, $supplier, 'B-A', 500, -3);
        $payload = ['bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'method' => 'cash', 'bills' => [$a->id]];

        $this->actingAs($owner)->post(route('app.payment-runs.store'), $payload);
        $this->post(route('app.payment-runs.store'), $payload)->assertSessionHasErrors('bills');

        $this->assertSame(1, PaymentVoucher::count());
    }

    public function test_withholding_tax_is_deducted_from_the_cash_on_the_first_payment(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $a = $this->bill($company, $supplier, 'B-WHT', 1000, -1, ['wht_amount' => 50]);

        $this->actingAs($owner)->post(route('app.payment-runs.store'), ['bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'method' => 'bank_transfer', 'bills' => [$a->id]]);

        $this->assertSame(950.0, (float) PaymentVoucher::firstOrFail()->amount);
        $this->assertSame(0.0, $a->fresh()->balanceDue());
    }

    public function test_over_threshold_payments_wait_for_approval(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $company->update(['payment_voucher_approval_threshold' => 400]);
        $a = $this->bill($company, $supplier, 'B-BIG', 500, -1);

        $this->actingAs($owner)->post(route('app.payment-runs.store'), ['bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'method' => 'bank_transfer', 'bills' => [$a->id]]);

        $this->assertSame('pending_approval', PaymentVoucher::firstOrFail()->status);
        $this->assertSame(500.0, $a->fresh()->balanceDue());
        $this->assertSame(0, JournalEntry::where('source_type', 'payment_voucher')->count());
    }
}
