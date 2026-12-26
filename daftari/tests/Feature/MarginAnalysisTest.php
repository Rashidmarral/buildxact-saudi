<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Salesperson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarginAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Margin Co', 'slug' => 'margin-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
    }

    private function client(string $name, ?Company $company = null): Client
    {
        return Client::create(['company_id' => ($company ?? $this->company)->id, 'name' => $name]);
    }

    private function item(float $cost = 40, ?Company $company = null): Item
    {
        return Item::create([
            'company_id' => ($company ?? $this->company)->id, 'name' => 'Widget '.uniqid(), 'item_type' => 'product',
            'unit_price' => 0, 'purchase_price' => $cost, 'vat_rate' => 15, 'is_active' => true,
        ]);
    }

    /** One invoice, one line: qty × price, with optional overrides on the invoice. */
    private function sale(Client $client, Item $item, float $qty, float $price, array $invoice = [], ?float $unitCost = null): Invoice
    {
        $inv = Invoice::create($invoice + [
            'company_id' => $client->company_id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->toDateString(),
            'currency' => 'SAR', 'subtotal' => $qty * $price, 'total' => $qty * $price,
        ]);
        InvoiceItem::create([
            'invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => $item->name,
            'quantity' => $qty, 'unit_price' => $price, 'unit_cost' => $unitCost, 'vat_rate' => 15,
            'vat_amount' => 0, 'line_total' => $qty * $price,
        ]);

        return $inv;
    }

    public function test_margin_by_customer_uses_the_cost_recorded_at_sale_time(): void
    {
        $a = $this->client('Alpha Trading');
        $b = $this->client('Beta Stores');
        $item = $this->item(cost: 90); // current cost has since risen to 90

        $this->sale($a, $item, 2, 100, unitCost: 40);   // revenue 200, cost 80  -> margin 120
        $this->sale($b, $item, 1, 100, unitCost: 40);   // revenue 100, cost 40  -> margin 60

        $response = $this->actingAs($this->owner)->get(route('app.reports.margin-analysis', ['from' => now()->startOfYear()->toDateString()]));
        $response->assertOk()->assertSee('Alpha Trading')->assertSee('Beta Stores');
        $response->assertSeeInOrder(['Alpha Trading', '200.00', '80.00', '120.00', '60.0%']);
        $response->assertSeeInOrder(['Beta Stores', '100.00', '40.00', '60.00']);
        // Totals: 300 revenue, 120 cost, 180 margin.
        $response->assertSee('180.00');
    }

    public function test_invoice_level_discount_and_exchange_rate_are_applied_to_revenue(): void
    {
        $client = $this->client('Dollar Buyer');
        $item = $this->item(cost: 10);

        // 1 × 1000 USD, 10% overall discount (100), rate 3.75 -> revenue 900 × 3.75 = 3375.00.
        $this->sale($client, $item, 1, 1000, ['discount_total' => 100, 'exchange_rate' => 3.75, 'currency' => 'USD'], unitCost: 400);

        $response = $this->actingAs($this->owner)->get(route('app.reports.margin-analysis'));
        $response->assertOk()->assertSee('3,375.00');
    }

    public function test_draft_cancelled_pending_and_imported_invoices_do_not_count(): void
    {
        $client = $this->client('Excluded Co');
        $item = $this->item();

        foreach (['draft', 'cancelled', 'pending_approval'] as $status) {
            $this->sale($client, $item, 1, 500, ['status' => $status]);
        }
        $this->sale($client, $item, 1, 500, ['is_imported' => true]);

        $this->actingAs($this->owner)->get(route('app.reports.margin-analysis'))
            ->assertOk()->assertDontSee('Excluded Co')->assertSee('No sales in this period.');
    }

    public function test_group_by_salesperson_and_month(): void
    {
        $client = $this->client('Grouped Client');
        $item = $this->item();
        $sp = Salesperson::create(['company_id' => $this->company->id, 'name' => 'Sara Seller']);

        $this->sale($client, $item, 1, 100, ['salesperson_id' => $sp->id, 'issue_date' => now()->startOfMonth()->toDateString()], unitCost: 30);
        $this->sale($client, $item, 1, 50, [], unitCost: 20);

        $this->actingAs($this->owner)->get(route('app.reports.margin-analysis', ['group' => 'salesperson']))
            ->assertOk()->assertSee('Sara Seller')->assertSee('(No salesperson)');

        $this->actingAs($this->owner)->get(route('app.reports.margin-analysis', ['group' => 'month']))
            ->assertOk()->assertSee(now()->format('Y-m'));
    }

    public function test_it_is_blocked_when_the_user_may_not_see_costs(): void
    {
        $this->company->update(['restrict_cost_visibility' => true]);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $this->company->id, 'status' => 'active']);

        $this->actingAs($member)->get(route('app.reports.margin-analysis'))->assertForbidden();
    }

    public function test_it_never_shows_another_companys_invoices(): void
    {
        $other = Company::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->sale($this->client('Foreign Customer', $other), $this->item(company: $other), 1, 900);

        $this->actingAs($this->owner)->get(route('app.reports.margin-analysis'))
            ->assertOk()->assertDontSee('Foreign Customer');
    }

    public function test_the_csv_export_lists_each_row(): void
    {
        $this->sale($this->client('Csv Client'), $this->item(), 2, 100, unitCost: 40);

        $csv = $this->actingAs($this->owner)->get(route('app.reports.margin-analysis', ['export' => 'csv']))->streamedContent();
        $this->assertStringContainsString('Csv Client', $csv);
        $this->assertStringContainsString('200.00', $csv);
        $this->assertStringContainsString('120.00', $csv);
    }

    public function test_item_profitability_now_agrees_with_the_same_rules(): void
    {
        $client = $this->client('Rule Client');
        $item = $this->item(cost: 10);
        $this->sale($client, $item, 1, 1000, ['discount_total' => 100, 'exchange_rate' => 3.75], unitCost: 400);
        $this->sale($client, $item, 1, 700, ['status' => 'pending_approval']);
        $this->sale($client, $item, 1, 700, ['is_imported' => true]);

        $this->actingAs($this->owner)->get(route('app.inventory.profitability'))
            ->assertOk()->assertSee('3,375.00')->assertDontSee('700.00');
    }

    public function test_item_profitability_accepts_a_custom_period(): void
    {
        $client = $this->client('Custom Period');
        $this->sale($client, $this->item(), 1, 100, unitCost: 40);

        $this->actingAs($this->owner)->get(route('app.inventory.profitability', [
            'period' => 'custom', 'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString(),
        ]))->assertOk()->assertSee('100.00');
    }
}
