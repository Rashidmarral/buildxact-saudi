<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataChangeLogTest extends TestCase
{
    use RefreshDatabase;

    private function setupUser(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_changing_an_item_price_records_before_and_after_but_unrelated_edits_do_not(): void
    {
        [$company, $owner] = $this->setupUser();
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 100, 'purchase_price' => 60]);
        $this->actingAs($owner);

        $item->update(['unit_price' => 120]);
        $item->update(['description' => 'just a note']);

        $logs = AuditLog::where('action', 'item.change')->get();
        $this->assertCount(1, $logs);
        $this->assertSame('100.00', $logs[0]->old_value['Selling price']);
        $this->assertSame('120.00', $logs[0]->new_value['Selling price']);
        $this->assertSame($owner->id, $logs[0]->admin_user_id);
        $this->assertSame($company->id, $logs[0]->company_id);
        $this->assertStringContainsString('Widget', $logs[0]->description);
    }

    public function test_bank_account_numbers_are_masked_in_the_log(): void
    {
        [$company, $owner] = $this->setupUser();
        $account = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'iban' => 'SA0380000000608010167519']);
        $this->actingAs($owner);

        $account->update(['iban' => 'SA4420000001234567891234']);

        $log = AuditLog::where('action', 'bank_account.change')->firstOrFail();
        $this->assertSame(str_repeat('•', 20).'7519', $log->old_value['IBAN']);
        $this->assertSame(str_repeat('•', 20).'1234', $log->new_value['IBAN']);
        $this->assertStringNotContainsString('SA44', json_encode($log->new_value));
    }

    public function test_warehouse_edits_are_logged_and_system_updates_and_background_jobs_are_not(): void
    {
        [$company, $owner] = $this->setupUser();
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Main']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'purchase_price' => 10]);

        // No signed-in user (a command or queued job): nothing is recorded.
        $warehouse->update(['name' => 'Renamed by job']);
        $this->assertSame(0, AuditLog::count());

        $this->actingAs($owner);
        $warehouse->update(['name' => 'Riyadh']);
        $this->assertSame(1, AuditLog::where('action', 'warehouse.change')->count());

        // A costing recalculation is not a person editing the price.
        ChangeLog::without(fn () => $item->update(['purchase_price' => 12.5]));
        $this->assertSame(0, AuditLog::where('action', 'item.change')->count());
    }

    public function test_only_changes_to_an_issued_bill_are_logged_not_a_draft_being_written(): void
    {
        [$company, $owner] = $this->setupUser();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Acme']);
        $bill = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-1', 'status' => 'draft', 'bill_date' => now(), 'due_date' => now(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR']);
        $this->actingAs($owner);

        $bill->update(['total' => 120]);
        $this->assertSame(0, AuditLog::where('action', 'bill.change')->count());

        $bill->update(['status' => 'posted']);
        $bill->update(['total' => 130]);
        $log = AuditLog::where('action', 'bill.change')->firstOrFail();
        $this->assertSame('120.00', $log->old_value['Total']);
        $this->assertStringContainsString('BILL-1', $log->description);
    }

    public function test_the_activity_page_shows_what_changed(): void
    {
        [$company, $owner] = $this->setupUser();
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 100]);
        $this->actingAs($owner);
        $item->update(['unit_price' => 120]);

        $this->get(route('app.activity.index'))->assertOk()->assertSee('Selling price')->assertSee('100.00')->assertSee('120');
    }
}
