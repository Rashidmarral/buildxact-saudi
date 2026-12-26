<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VoidReasonTest extends TestCase
{
    use RefreshDatabase;

    private function bill(bool $required): array
    {
        $c = Company::create(['name' => 'V', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'require_void_reason' => $required]);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        TaxRate::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $c->id, 'name' => 'Sup']);
        $bill = Bill::create(['company_id' => $c->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'posted', 'bill_date' => now(), 'due_date' => now()->addDays(30), 'subtotal' => 0, 'vat_amount' => 0, 'total' => 0]);
        $this->actingAs($u);

        return [$c, $bill];
    }

    public function test_a_reason_is_optional_by_default_and_kept_when_given(): void
    {
        [, $bill] = $this->bill(false);

        $this->post(route('app.bills.void', $bill))->assertSessionDoesntHaveErrors();
        $this->assertSame('void', $bill->fresh()->status);

        [, $bill2] = $this->bill(false);
        $this->post(route('app.bills.void', $bill2), ['reason' => 'Entered twice'])->assertSessionDoesntHaveErrors();
        $log = AuditLog::where('action', 'bill.void')->where('subject_id', $bill2->id)->firstOrFail();
        $this->assertStringContainsString('Entered twice', $log->description);
        $this->assertSame('Entered twice', $log->new_value['reason']);
    }

    public function test_when_required_a_void_without_a_reason_is_refused(): void
    {
        [, $bill] = $this->bill(true);

        $this->post(route('app.bills.void', $bill))->assertSessionHasErrors('reason');
        $this->post(route('app.bills.void', $bill), ['reason' => 'ab'])->assertSessionHasErrors('reason');
        $this->assertSame('posted', $bill->fresh()->status);

        $this->post(route('app.bills.void', $bill), ['reason' => 'Supplier cancelled the order'])->assertSessionDoesntHaveErrors();
        $this->assertSame('void', $bill->fresh()->status);
    }

    public function test_bulk_void_is_blocked_while_a_reason_is_required(): void
    {
        [, $bill] = $this->bill(true);

        $this->post(route('app.bills.bulk-void'), ['ids' => [$bill->id]])->assertSessionHasErrors('bills');
        $this->assertSame('posted', $bill->fresh()->status);
    }

    public function test_the_forms_show_a_required_reason_box_and_the_setting_saves(): void
    {
        [$c, $bill] = $this->bill(true);

        $this->get(route('app.bills.show', $bill))->assertOk()->assertSee('name="reason"', false)->assertSee('required', false);
        $this->assertTrue($c->fresh()->require_void_reason);
    }
}
