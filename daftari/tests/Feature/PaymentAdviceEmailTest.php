<?php

namespace Tests\Feature;

use App\Mail\PaymentAdviceMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PaymentAdviceEmailTest extends TestCase
{
    use RefreshDatabase;

    private function make(string $status, ?string $supplierEmail, ?string $partyEmail = null): array
    {
        $company = Company::create(['name' => 'Adv Co', 'slug' => 'adv-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sup = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S1', 'name' => 'Vendor', 'email' => $supplierEmail]);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'is_active' => true]);
        $v = PaymentVoucher::forceCreate(['company_id' => $company->id, 'bank_account_id' => $bank->id, 'supplier_id' => $sup->id, 'voucher_number' => 'PV-9',
            'payee_name' => 'Vendor', 'party_email' => $partyEmail, 'date' => '2027-03-05', 'amount' => 575, 'method' => 'bank_transfer', 'reference' => 'TRX-1', 'status' => $status]);

        return [$owner, $v];
    }

    public function test_issued_voucher_is_advised_and_recorded(): void
    {
        Mail::fake();
        [$owner, $v] = $this->make('issued', 'vendor@example.com');

        $this->actingAs($owner)->post(route('app.payment-vouchers.email-advice', $v))->assertSessionHas('status');

        Mail::assertQueued(PaymentAdviceMail::class, fn ($m) => $m->hasTo('vendor@example.com'));
        $html = (new PaymentAdviceMail($v->fresh()))->render();
        $this->assertStringContainsString('PV-9', $html);
        $this->assertStringContainsString('TRX-1', $html);
        $this->assertSame('vendor@example.com', $v->fresh()->advice_emailed_to);
        $this->assertNotNull($v->fresh()->advice_emailed_at);
        $this->actingAs($owner)->get(route('app.payment-vouchers.show', $v))->assertOk()->assertSee('Email advice again');
    }

    public function test_falls_back_to_the_voucher_email_and_refuses_when_there_is_none_or_not_issued(): void
    {
        Mail::fake();
        [$owner, $v] = $this->make('issued', null, 'payee@example.com');
        $this->actingAs($owner)->post(route('app.payment-vouchers.email-advice', $v))->assertSessionHas('status');
        Mail::assertQueued(PaymentAdviceMail::class, fn ($m) => $m->hasTo('payee@example.com'));

        [$o2, $none] = $this->make('issued', null);
        $this->actingAs($o2)->post(route('app.payment-vouchers.email-advice', $none))->assertSessionHasErrors('email');

        [$o3, $pending] = $this->make('pending_approval', 'x@example.com');
        $this->actingAs($o3)->post(route('app.payment-vouchers.email-advice', $pending))->assertSessionHasErrors('email');
        $this->assertNull($pending->fresh()->advice_emailed_at);
    }
}
