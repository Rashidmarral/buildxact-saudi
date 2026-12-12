<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Company;
use App\Models\RecurringBill;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RecurringBillTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'RB Co.', 'slug' => 'rb-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Landlord', 'type' => 'company']);

        return [$company, $owner, $supplier];
    }

    private function payload(Supplier $supplier, array $extra = []): array
    {
        return $extra + [
            'supplier_id' => $supplier->id, 'title' => 'Office rent', 'frequency' => 'monthly', 'start_date' => '2026-01-01', 'due_days' => 15,
            'items' => [['description' => 'Rent', 'quantity' => 1, 'unit_price' => 5000, 'vat_rate' => 15]],
        ];
    }

    public function test_creating_a_schedule_and_generating_draft_bills_with_catch_up(): void
    {
        [, $owner, $supplier] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-bills.store'), $this->payload($supplier))->assertSessionHasNoErrors();
        $recurring = RecurringBill::firstOrFail();

        Carbon::setTestNow('2026-03-05');
        $this->artisan('bills:generate-recurring')->assertSuccessful();
        $this->artisan('bills:generate-recurring')->assertSuccessful(); // nothing more due

        $bills = Bill::orderBy('bill_date')->get();
        $this->assertCount(3, $bills); // Jan, Feb, Mar
        $this->assertSame(['2026-01-01', '2026-02-01', '2026-03-01'], $bills->map(fn ($b) => $b->bill_date->toDateString())->all());
        $this->assertSame('draft', $bills->first()->status);
        $this->assertSame(5750.0, (float) $bills->first()->total);
        $this->assertSame('2026-01-16', $bills->first()->due_date->toDateString());
        $this->assertSame('2026-04-01', $recurring->fresh()->next_run_date->toDateString());
        $this->assertSame(3, $recurring->fresh()->generated_count);
        Carbon::setTestNow();
    }

    public function test_end_date_completes_the_schedule_and_paused_ones_do_not_run(): void
    {
        [, $owner, $supplier] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-bills.store'), $this->payload($supplier, ['end_date' => '2026-02-15']));
        $this->post(route('app.recurring-bills.store'), $this->payload($supplier, ['title' => 'Paused one']));
        RecurringBill::where('title', 'Paused one')->first()->update(['status' => 'paused']);

        Carbon::setTestNow('2026-06-01');
        $this->artisan('bills:generate-recurring');
        $this->assertSame(2, Bill::count());
        $this->assertSame('completed', RecurringBill::where('title', 'Office rent')->first()->status);
        Carbon::setTestNow();
    }

    public function test_pause_resume_delete_and_pages(): void
    {
        [, $owner, $supplier] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-bills.store'), $this->payload($supplier));
        $r = RecurringBill::firstOrFail();

        $this->get(route('app.recurring-bills.index'))->assertOk()->assertSee('Office rent');
        $this->get(route('app.recurring-bills.create'))->assertOk();
        $this->post(route('app.recurring-bills.pause', $r));
        $this->assertSame('paused', $r->fresh()->status);
        $this->post(route('app.recurring-bills.resume', $r));
        $this->assertSame('active', $r->fresh()->status);
        $this->delete(route('app.recurring-bills.destroy', $r));
        $this->assertSame(0, RecurringBill::count());
    }

    public function test_another_companys_supplier_is_rejected(): void
    {
        [, $owner] = $this->setUpAll();
        [, , $foreign] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.recurring-bills.store'), $this->payload($foreign))->assertSessionHasErrors('supplier_id');
    }
}
