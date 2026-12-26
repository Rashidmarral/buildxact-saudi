<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RecurringInvoiceUpliftTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function schedule(array $over = []): array
    {
        $company = Company::create(['name' => 'U Co', 'slug' => 'u-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Tenant']);
        $s = RecurringInvoice::create(array_merge([
            'company_id' => $company->id, 'client_id' => $client->id, 'created_by' => $owner->id, 'title' => 'Rent',
            'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30,
            'start_date' => '2026-01-01', 'next_run_date' => '2026-12-01',
            'uplift_percent' => 5, 'uplift_every_months' => 12, 'discount_type' => 'fixed', 'discount_value' => 0, 'retention_rate' => 0, 'status' => 'active', 'generated_count' => 0,
        ], $over));
        RecurringInvoiceItem::create(['recurring_invoice_id' => $s->id, 'description' => 'Rent', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 15, 'sort_order' => 0]);

        return [$company, $owner, $s];
    }

    public function test_prices_rise_on_the_anniversary_and_stay_raised(): void
    {
        [, , $s] = $this->schedule();

        // 2026-12-01 is before the first anniversary (2027-01-01): no change.
        $first = $s->generateInvoice();
        $this->assertEquals(1000, $first->items()->first()->unit_price);
        $this->assertNull($s->fresh()->last_uplift_at);

        $s->refresh();                                   // next run is now 2027-01-01
        $this->assertSame('2027-01-01', $s->next_run_date->toDateString());
        $second = $s->generateInvoice();
        $this->assertEquals(1050, $second->items()->first()->unit_price);
        $this->assertSame('2027-01-01', $s->fresh()->last_uplift_at->toDateString());
        $this->assertEquals(1050, $s->items()->first()->unit_price, 'template itself was repriced');

        $third = $s->fresh()->generateInvoice();         // 2027-02-01: same price, no second increase
        $this->assertEquals(1050, $third->items()->first()->unit_price);
    }

    public function test_a_fixed_line_discount_scales_with_the_price(): void
    {
        [, , $s] = $this->schedule(['next_run_date' => '2027-01-01']);
        $line = $s->items()->first();
        $line->update(['unit_price' => 450, 'list_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20]);

        $this->assertTrue($s->fresh()->applyUpliftIfDue());
        $line->refresh();
        $this->assertEquals(472.50, $line->unit_price);
        $this->assertEquals(493.50, $line->list_price);
        $this->assertEquals(21.00, $line->discount_value);
    }

    public function test_no_uplift_when_not_configured(): void
    {
        [, , $s] = $this->schedule(['uplift_percent' => null, 'uplift_every_months' => null, 'next_run_date' => '2030-01-01']);

        $this->assertFalse($s->applyUpliftIfDue());
        $this->assertEquals(1000, $s->generateInvoice()->items()->first()->unit_price);
    }

    public function test_form_saves_the_increase_and_starts_the_clock_when_enabled_later(): void
    {
        Carbon::setTestNow('2027-06-15');
        [$company, $owner, $s] = $this->schedule(['uplift_percent' => null, 'uplift_every_months' => null]);

        $payload = [
            'title' => 'Rent', 'client_id' => $s->client_id, 'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30,
            'start_date' => '2026-01-01', 'uplift_percent' => 3.5, 'uplift_every_months' => 12,
            'items' => [['description' => 'Rent', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 15]],
        ];
        $this->actingAs($owner)->put(route('app.recurring-invoices.update', $s), $payload)->assertRedirect();

        $s->refresh();
        $this->assertEquals(3.5, (float) $s->uplift_percent);
        $this->assertSame(12, (int) $s->uplift_every_months);
        $this->assertSame('2027-06-15', $s->last_uplift_at->toDateString(), 'clock starts today, no surprise jump');
    }
}
