<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "please look into hamly setting page specially rounding mode we don't
 * have this feature and that is more important for me now" — Hamly
 * ERP's Business Settings offers four rounding modes (Half up
 * (recommended), Half even (banker's), Always up, Always down) for how
 * a line's VAT/total rounds to the currency's decimal places. Adds the
 * same setting here: a new Company::rounding_mode column (default
 * half_up, matching plain round()'s own prior behaviour exactly, so no
 * existing company's figures change unless they explicitly pick
 * something else), wired through every line-item model's recalculate()
 * via Money::roundForCompany().
 */
class CompanyRoundingModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Money::clearCache();
    }

    private function makeCompany(string $roundingMode = 'half_up'): Company
    {
        $company = Company::create(['name' => 'Rounding Co.', 'slug' => 'rounding-'.uniqid(), 'rounding_mode' => $roundingMode]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_the_settings_page_shows_and_saves_the_chosen_rounding_mode(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner)->get(route('app.settings.index'))
            ->assertOk()
            ->assertSee(__('Rounding mode'));

        $this->actingAs($owner)->put(route('app.settings.update'), [
            'name' => $company->name,
            'invoice_prefix' => 'INV',
            'primary_customer_type' => 'b2b',
            'negative_number_format' => 'minus',
            'rounding_mode' => 'always_up',
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame('always_up', $company->fresh()->rounding_mode);
    }

    public function test_an_invalid_rounding_mode_is_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner)->put(route('app.settings.update'), [
            'name' => $company->name,
            'invoice_prefix' => 'INV',
            'primary_customer_type' => 'b2b',
            'negative_number_format' => 'minus',
            'rounding_mode' => 'round_to_nearest_moon_phase',
        ])->assertSessionHasErrors('rounding_mode');
    }

    public function test_always_up_rounding_actually_changes_a_real_invoices_computed_vat_and_total(): void
    {
        $company = $this->makeCompany('always_up');
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client A']);

        // 12.34 * 15% = 1.851 exactly — half_up would land on 1.85
        // (nearest), always_up must push it to 1.86 regardless.
        $this->actingAs($owner)->post(route('app.invoices.store'), [
            'client_id' => $client->id,
            'type' => 'standard',
            'issue_date' => now()->toDateString(),
            'items' => [
                ['description' => 'Service', 'quantity' => 1, 'unit_price' => 12.34, 'vat_rate' => 15],
            ],
        ])->assertSessionDoesntHaveErrors();

        $line = Invoice::latest('id')->first()->items()->first();

        $this->assertSame(1.86, (float) $line->vat_amount);
        $this->assertSame(14.20, (float) $line->line_total);
    }

    public function test_half_up_is_the_default_and_matches_the_prior_unconfigurable_behaviour(): void
    {
        $company = $this->makeCompany(); // default half_up
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client A']);

        $this->actingAs($owner)->post(route('app.invoices.store'), [
            'client_id' => $client->id,
            'type' => 'standard',
            'issue_date' => now()->toDateString(),
            'items' => [
                ['description' => 'Service', 'quantity' => 1, 'unit_price' => 12.34, 'vat_rate' => 15],
            ],
        ])->assertSessionDoesntHaveErrors();

        $line = Invoice::latest('id')->first()->items()->first();

        $this->assertSame(1.85, (float) $line->vat_amount, 'plain round()\'s own prior behaviour — unchanged for a company that never touches this setting');
        $this->assertSame(14.19, (float) $line->line_total);
    }

    public function test_the_setting_also_applies_to_quotation_lines_not_only_invoices(): void
    {
        $company = $this->makeCompany('always_down');
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client A']);

        // 12.34 * 15% = 1.851 — always_down must truncate to 1.85 even
        // though it's extremely close to 1.86.
        $this->actingAs($owner)->post(route('app.quotations.store'), [
            'client_id' => $client->id,
            'type' => 'quotation',
            'issue_date' => now()->toDateString(),
            'expiry_date' => now()->addDays(30)->toDateString(),
            'items' => [
                ['description' => 'Service', 'quantity' => 1, 'unit_price' => 12.34, 'vat_rate' => 15],
            ],
        ])->assertSessionDoesntHaveErrors();

        $line = Quotation::latest('id')->first()->items()->first();

        $this->assertSame(1.85, (float) $line->vat_amount);
        $this->assertSame(14.19, (float) $line->line_total);
    }
}
