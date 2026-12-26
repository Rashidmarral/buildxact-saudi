<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\Salesperson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationPipelineReportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Pipe Co', 'slug' => 'pipe-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->client = Client::create(['company_id' => $this->company->id, 'name' => 'Pipeline Client']);
    }

    private function quote(string $status, float $subtotal, array $extra = []): Quotation
    {
        return Quotation::forceCreate($extra + [
            'company_id' => $this->company->id, 'client_id' => $this->client->id, 'quotation_number' => 'Q-'.uniqid(),
            'type' => 'quotation', 'status' => $status, 'issue_date' => now()->toDateString(), 'currency' => 'SAR',
            'subtotal' => $subtotal, 'discount_total' => 0, 'vat_total' => 0, 'total' => $subtotal,
        ]);
    }

    public function test_funnel_counts_win_rate_and_values(): void
    {
        $sp = Salesperson::create(['company_id' => $this->company->id, 'name' => 'Sam Sales']);
        $this->quote('accepted', 1000, ['salesperson_id' => $sp->id, 'issue_date' => now()->subDays(10)->toDateString(), 'accepted_at' => now()->subDays(6)]);   // 4 days
        $this->quote('converted', 500, ['salesperson_id' => $sp->id, 'issue_date' => now()->subDays(10)->toDateString(), 'accepted_at' => now()->subDays(8)]);  // 2 days
        $this->quote('rejected', 300, ['salesperson_id' => $sp->id]);
        $this->quote('expired', 200, ['salesperson_id' => $sp->id]);
        $this->quote('issued', 100, ['salesperson_id' => $sp->id]);
        // Not part of the funnel:
        $this->quote('draft', 9999);
        $this->quote('pending_approval', 9999);
        $this->quote('superseded', 9999);

        $response = $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline'))->assertOk();
        $o = $response->viewData('overall');

        $this->assertSame(5, $o['sent']);
        $this->assertSame(2, $o['won']);
        $this->assertSame(1, $o['lost']);
        $this->assertSame(1, $o['expired']);
        $this->assertSame(1, $o['open']);
        $this->assertSame(50.0, $o['win_rate']);          // 2 won of 4 decided
        $this->assertSame(1500.0, $o['value_won']);
        $this->assertSame(2100.0, $o['value_sent']);
        $this->assertSame(3.0, $o['avg_days']);            // (4 + 2) / 2
        $response->assertSee('Sam Sales');
    }

    public function test_value_uses_net_after_discount_and_skips_other_currencies(): void
    {
        $this->quote('accepted', 1000, ['discount_total' => 100]);
        $this->quote('accepted', 5000, ['currency' => 'USD']);

        $o = $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline'))->viewData('overall');

        $this->assertSame(900.0, $o['value_won']);
        $this->assertSame(2, $o['won']);
        $this->assertSame(1, $o['foreign']);
    }

    public function test_period_type_and_grouping(): void
    {
        $this->quote('accepted', 100);
        $this->quote('accepted', 100, ['issue_date' => now()->subYears(2)->toDateString()]);
        $this->quote('accepted', 100, ['type' => 'proforma']);

        $this->assertSame(1, $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline'))->viewData('overall')['sent']);
        $this->assertSame(1, $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline', ['type' => 'proforma']))->viewData('overall')['sent']);
        $this->assertSame(2, $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline', ['from' => now()->subYears(3)->toDateString()]))->viewData('overall')['sent']);

        $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline', ['group' => 'customer']))->assertOk()->assertSee('Pipeline Client');
        $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline', ['group' => 'month']))->assertOk()->assertSee(now()->format('Y-m'));
        $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline'))->assertOk()->assertSee('(No salesperson)');
    }

    public function test_win_rate_is_blank_when_nothing_is_decided(): void
    {
        $this->quote('issued', 100);

        $response = $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline'))->assertOk();
        $this->assertNull($response->viewData('overall')['win_rate']);
        $this->assertNull($response->viewData('overall')['avg_days']);
    }

    public function test_it_never_counts_another_companys_quotations_and_exports_csv(): void
    {
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $otherClient = Client::create(['company_id' => $other->id, 'name' => 'Foreign Buyer']);
        Quotation::forceCreate(['company_id' => $other->id, 'client_id' => $otherClient->id, 'quotation_number' => 'Q-X', 'type' => 'quotation', 'status' => 'accepted', 'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 777, 'discount_total' => 0, 'vat_total' => 0, 'total' => 777]);
        $this->quote('accepted', 100);

        $this->assertSame(1, $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline'))->viewData('overall')['sent']);

        $csv = $this->actingAs($this->owner)->get(route('app.reports.quotation-pipeline', ['export' => 'csv']))->streamedContent();
        $this->assertStringContainsString('100.00', $csv);
        $this->assertStringNotContainsString('777', $csv);
    }
}
