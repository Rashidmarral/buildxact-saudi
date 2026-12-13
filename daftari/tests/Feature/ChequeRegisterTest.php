<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ChequeRegisterTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        return [$company, $owner, $bank];
    }

    private function receive($owner, $bank, string $no, int $days, float $amount = 1000): ReceiptVoucher
    {
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'party_type' => 'manual', 'payer_name' => 'Walk-in', 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cheque',
            'cheque_number' => $no, 'cheque_date' => now()->addDays($days)->toDateString(),
        ])->assertSessionDoesntHaveErrors();

        return ReceiptVoucher::where('cheque_number', $no)->firstOrFail();
    }

    public function test_register_lists_received_and_written_cheques_with_totals_and_filters(): void
    {
        [$company, $owner, $bank] = $this->setUpCompany();
        $this->receive($owner, $bank, 'IN-DUE', 0, 1000);
        $this->receive($owner, $bank, 'IN-LATER', 30, 500);

        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supp', 'is_active' => true]);
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => $supplier->name, 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'amount' => 700, 'method' => 'cheque',
            'cheque_number' => 'OUT-1', 'cheque_date' => now()->addDays(10)->toDateString(),
        ])->assertSessionDoesntHaveErrors();

        $page = $this->actingAs($owner)->get(route('app.cheques.index'))->assertOk();
        $page->assertSee('IN-DUE')->assertSee('IN-LATER');
        $this->assertSame(1500.0, $page->viewData('receivable'));
        $this->assertSame(1, $page->viewData('dueCount'));

        $this->actingAs($owner)->get(route('app.cheques.index', ['status' => 'due']))
            ->assertSee('IN-DUE')->assertDontSee('IN-LATER');
        $this->actingAs($owner)->get(route('app.cheques.index', ['direction' => 'out', 'status' => 'all']))
            ->assertSee('OUT-1')->assertDontSee('IN-DUE');
    }

    public function test_clear_from_the_register_matches_the_voucher_action(): void
    {
        [, $owner, $bank] = $this->setUpCompany();
        $v = $this->receive($owner, $bank, 'C-1', 0);

        $this->actingAs($owner)->post(route('app.cheques.clear', ['in', $v->id]))->assertSessionDoesntHaveErrors();

        $this->assertNotNull($v->fresh()->cheque_cleared_at);
        $this->actingAs($owner)->get(route('app.cheques.index', ['status' => 'cleared']))->assertSee('C-1');
        $this->actingAs($owner)->get(route('app.cheques.index'))->assertDontSee('C-1');
    }

    public function test_bounce_voids_the_voucher_and_records_the_date(): void
    {
        [, $owner, $bank] = $this->setUpCompany();
        $v = $this->receive($owner, $bank, 'B-1', 0);

        $this->actingAs($owner)->post(route('app.cheques.bounce', ['in', $v->id]));

        $v->refresh();
        $this->assertSame('void', $v->status);
        $this->assertNotNull($v->cheque_bounced_at);
        $this->actingAs($owner)->get(route('app.cheques.index', ['status' => 'bounced']))->assertSee('B-1');
    }

    public function test_a_cleared_cheque_cannot_be_bounced(): void
    {
        [, $owner, $bank] = $this->setUpCompany();
        $v = $this->receive($owner, $bank, 'X-1', 0);
        $this->actingAs($owner)->post(route('app.cheques.clear', ['in', $v->id]));

        $this->actingAs($owner)->post(route('app.cheques.bounce', ['in', $v->id]));

        $this->assertNull($v->fresh()->cheque_bounced_at);
        $this->assertSame('issued', $v->fresh()->status);
    }

    public function test_another_company_cannot_clear_or_bounce_my_cheque(): void
    {
        [, $owner, $bank] = $this->setUpCompany();
        $v = $this->receive($owner, $bank, 'M-1', 0);
        [, $other] = $this->setUpCompany();

        $this->actingAs($other)->post(route('app.cheques.clear', ['in', $v->id]))->assertNotFound();
        $this->actingAs($other)->post(route('app.cheques.bounce', ['in', $v->id]))->assertNotFound();
    }

    public function test_daily_reminder_notifies_only_when_cheques_are_due(): void
    {
        Notification::fake();
        [, $owner, $bank] = $this->setUpCompany();

        $this->artisan('cheques:send-due-reminders')->assertSuccessful();
        Notification::assertNothingSent();

        $this->receive($owner, $bank, 'R-1', 1);
        $this->artisan('cheques:send-due-reminders')->assertSuccessful();
        Notification::assertSentTo($owner, \App\Notifications\GenericNotification::class);
    }
}
