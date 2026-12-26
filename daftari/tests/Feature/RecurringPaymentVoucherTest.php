<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\RecurringPaymentVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RecurringPaymentVoucherTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(array $companyExtra = []): array
    {
        $company = Company::create(['name' => 'RP Co.', 'slug' => 'rp-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'] + $companyExtra);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'is_active' => true]);

        return [$company, $owner, $bank];
    }

    private function payload(BankAccount $bank, array $extra = []): array
    {
        return $extra + [
            'title' => 'Office rent', 'bank_account_id' => $bank->id, 'payee_name' => 'Landlord', 'amount' => 3000,
            'method' => 'bank_transfer', 'frequency' => 'monthly', 'start_date' => '2026-01-01',
        ];
    }

    public function test_generates_posted_vouchers_with_catch_up_and_is_idempotent(): void
    {
        [, $owner, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-payments.store'), $this->payload($bank))->assertSessionHasNoErrors();
        $recurring = RecurringPaymentVoucher::firstOrFail();

        Carbon::setTestNow('2026-03-05');
        $this->artisan('vouchers:generate-recurring')->assertSuccessful();
        $this->artisan('vouchers:generate-recurring')->assertSuccessful();

        $vouchers = PaymentVoucher::orderBy('date')->get();
        $this->assertCount(3, $vouchers);
        $this->assertSame(['2026-01-01', '2026-02-01', '2026-03-01'], $vouchers->map(fn ($v) => $v->date->toDateString())->all());
        $this->assertSame('issued', $vouchers->first()->status);
        $this->assertSame(3000.0, (float) $vouchers->first()->amount);
        $this->assertSame(3, JournalEntry::where('source_type', 'payment_voucher')->count());
        $this->assertSame('2026-04-01', $recurring->fresh()->next_run_date->toDateString());
        Carbon::setTestNow();
    }

    public function test_amounts_at_the_approval_threshold_wait_for_approval(): void
    {
        [, $owner, $bank] = $this->setUpAll(['payment_voucher_approval_threshold' => 2000]);
        $this->actingAs($owner)->post(route('app.recurring-payments.store'), $this->payload($bank));

        Carbon::setTestNow('2026-01-02');
        $this->artisan('vouchers:generate-recurring')->assertSuccessful();

        $this->assertSame('pending_approval', PaymentVoucher::firstOrFail()->status);
        $this->assertSame(0, JournalEntry::where('source_type', 'payment_voucher')->count());
        Carbon::setTestNow();
    }

    public function test_locked_period_keeps_the_date_and_retries(): void
    {
        [$company, $owner, $bank] = $this->setUpAll(['accounting_lock_date' => '2026-01-31']);
        $this->actingAs($owner)->post(route('app.recurring-payments.store'), $this->payload($bank));
        $recurring = RecurringPaymentVoucher::firstOrFail();

        Carbon::setTestNow('2026-01-10');
        $this->artisan('vouchers:generate-recurring')->assertSuccessful();

        $this->assertSame(0, PaymentVoucher::count());
        $this->assertSame('2026-01-01', $recurring->fresh()->next_run_date->toDateString());
        $this->assertSame(0, $recurring->fresh()->generated_count);
        Carbon::setTestNow();
    }

    public function test_end_date_completes_and_paused_schedules_do_not_run(): void
    {
        [, $owner, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-payments.store'), $this->payload($bank, ['end_date' => '2026-02-15']));
        $recurring = RecurringPaymentVoucher::firstOrFail();

        $this->actingAs($owner)->post(route('app.recurring-payments.pause', $recurring));
        Carbon::setTestNow('2026-06-01');
        $this->artisan('vouchers:generate-recurring')->assertSuccessful();
        $this->assertSame(0, PaymentVoucher::count());

        $this->actingAs($owner)->post(route('app.recurring-payments.resume', $recurring));
        $this->artisan('vouchers:generate-recurring')->assertSuccessful();
        $this->assertSame(2, PaymentVoucher::count());
        $this->assertSame('completed', $recurring->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_supplier_is_used_as_payee_and_other_companies_cannot_be_referenced(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Acme Leasing', 'type' => 'company']);
        $this->actingAs($owner)->post(route('app.recurring-payments.store'), $this->payload($bank, ['supplier_id' => $supplier->id, 'payee_name' => null]))->assertSessionHasNoErrors();
        $this->assertSame('Acme Leasing', RecurringPaymentVoucher::firstOrFail()->payee_name);

        [, , $otherBank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-payments.store'), $this->payload($otherBank))->assertSessionHasErrors('bank_account_id');
    }

    public function test_pages_render_and_other_company_schedules_are_hidden(): void
    {
        [, $owner, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-payments.store'), $this->payload($bank));
        $this->actingAs($owner)->get(route('app.recurring-payments.index'))->assertOk()->assertSee('Office rent');
        $this->actingAs($owner)->get(route('app.recurring-payments.create'))->assertOk();

        [, $other] = $this->setUpAll();
        $this->actingAs($other)->get(route('app.recurring-payments.index'))->assertOk()->assertDontSee('Office rent');
    }
}
