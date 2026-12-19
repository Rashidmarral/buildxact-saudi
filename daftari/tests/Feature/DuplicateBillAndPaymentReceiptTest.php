<?php

namespace Tests\Feature;

use App\Mail\InvoicePaymentReceivedMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DuplicateBillAndPaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function boot2(array $company = []): array
    {
        $c = Company::create(array_merge(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'], $company));
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);

        return [$c, $u];
    }

    private function billPayload(Supplier $s, string $ref, array $extra = []): array
    {
        return array_merge([
            'supplier_id' => $s->id, 'supplier_reference' => $ref, 'bill_date' => now()->toDateString(),
            'items' => [['description' => 'Stuff', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]],
        ], $extra);
    }

    public function test_duplicate_reference_is_blocked_only_when_setting_on_and_can_be_overridden(): void
    {
        [$c, $u] = $this->boot2(['duplicate_bill_guard' => true]);
        $s = Supplier::create(['company_id' => $c->id, 'name' => 'Sup']);

        $this->post(route('app.bills.store'), $this->billPayload($s, 'INV-77'))->assertSessionHasNoErrors();
        $this->post(route('app.bills.store'), $this->billPayload($s, ' inv-77 '))->assertSessionHasErrors('supplier_reference');
        $this->assertSame(1, Bill::withoutGlobalScopes()->count());

        $this->post(route('app.bills.store'), $this->billPayload($s, 'INV-77', ['confirm_duplicate' => 1]))->assertSessionHasNoErrors();
        $this->assertSame(2, Bill::withoutGlobalScopes()->count());
    }

    public function test_guard_off_by_default_and_other_supplier_allowed(): void
    {
        [$c, $u] = $this->boot2();
        $s = Supplier::create(['company_id' => $c->id, 'name' => 'Sup']);
        $this->post(route('app.bills.store'), $this->billPayload($s, 'X1'))->assertSessionHasNoErrors();
        $this->post(route('app.bills.store'), $this->billPayload($s, 'X1'))->assertSessionHasNoErrors();
        $this->assertSame(2, Bill::withoutGlobalScopes()->count());

        $c->update(['duplicate_bill_guard' => true]);
        $other = Supplier::create(['company_id' => $c->id, 'name' => 'Other']);
        $this->post(route('app.bills.store'), $this->billPayload($other, 'X1'))->assertSessionHasNoErrors();
    }

    private function invoice(Company $c, ?string $email, array $o = []): Invoice
    {
        $client = Client::create(['company_id' => $c->id, 'name' => 'Cl', 'email' => $email]);

        return Invoice::withoutGlobalScopes()->create(array_merge([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(10)->toDateString(),
            'status' => 'sent', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ], $o));
    }

    public function test_payment_receipt_emailed_only_when_enabled_and_client_has_email(): void
    {
        Mail::fake();
        [$c] = $this->boot2(['payment_receipt_email' => true]);
        $withEmail = $this->invoice($c, 'a@example.com');
        $noEmail = $this->invoice($c, null);
        $imported = $this->invoice($c, 'b@example.com', ['is_imported' => true]);

        foreach ([$withEmail, $noEmail, $imported] as $inv) {
            $inv->invoicePayments()->create(['amount' => 50, 'paid_at' => now()->toDateString(), 'method' => 'cash']);
        }

        Mail::assertQueued(InvoicePaymentReceivedMail::class, 1);
        Mail::assertQueued(InvoicePaymentReceivedMail::class, fn ($m) => $m->hasTo('a@example.com'));
    }

    public function test_no_email_when_setting_off_and_mail_renders(): void
    {
        Mail::fake();
        [$c] = $this->boot2();
        $inv = $this->invoice($c, 'a@example.com');
        $payment = $inv->invoicePayments()->create(['amount' => 50, 'paid_at' => now()->toDateString(), 'method' => 'cash']);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        $html = (new InvoicePaymentReceivedMail($payment->setRelation('invoice', $inv->load('client', 'company'))))->render();
        $this->assertStringContainsString($inv->invoice_number, $html);
    }
}
