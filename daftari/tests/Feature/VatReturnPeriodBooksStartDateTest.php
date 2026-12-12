<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "my company financial year starts from 01 January 2026 but on
 * recording vat it shows me 2025 return overdue" — the VAT Returns
 * status list always generated periods for last year and this year,
 * with no way to tell "this company's books don't go back that far" —
 * fiscal_year_start is only a recurring month (1–12), never a year.
 * Company::books_start_date is the new one-time setup date that fixes
 * that: a period ending before it is left off the list entirely instead
 * of showing as overdue.
 */
class VatReturnPeriodBooksStartDateTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(?string $booksStartDate = null): array
    {
        $plan = Plan::create([
            'name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000,
            'is_active' => true, 'has_vat_return_report' => true,
        ]);
        $company = Company::create([
            'name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR',
            'books_start_date' => $booksStartDate,
        ]);
        Subscription::create([
            'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(),
        ]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_without_a_books_start_date_last_years_unfiled_periods_still_show_as_overdue(): void
    {
        [, $owner] = $this->makeOwner();

        $this->actingAs($owner)->get(route('app.reports.vat-returns.index'))
            ->assertOk()
            ->assertSee((string) (now()->year - 1));
    }

    public function test_a_books_start_date_this_year_hides_last_years_periods_entirely(): void
    {
        [, $owner] = $this->makeOwner(now()->startOfYear()->toDateString());

        $response = $this->actingAs($owner)->get(route('app.reports.vat-returns.index'));

        $response->assertOk();
        // Nothing from last year appears on the status list at all — not
        // as "Overdue", not as anything else, since the company's own
        // books never reached back that far.
        $response->assertDontSee((string) (now()->year - 1));
    }
}
