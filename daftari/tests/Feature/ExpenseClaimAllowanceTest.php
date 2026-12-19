<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseClaim;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseClaimAllowanceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Field Co.', 'slug' => 'field-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'mileage_rate' => 0.5, 'per_diem_rate' => 150]);
        Account::seedSystemAccounts($this->company->id);
        AccountMapping::seedDefaults($this->company->id);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->staff = User::factory()->create(['role' => 'member', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->staff->roles()->attach(Role::create(['company_id' => $this->company->id, 'name' => 'Claimant', 'slug' => 'claimant', 'permissions' => ['expenses']])->id);
    }

    private function claim(array $items): array
    {
        return ['title' => 'Site visit', 'items' => $items];
    }

    public function test_mileage_and_per_diem_are_priced_from_the_company_rate_not_the_browser(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->claim([
            ['kind' => 'mileage', 'expense_date' => now()->toDateString(), 'description' => 'Riyadh to Jeddah', 'quantity' => 120, 'gross_amount' => 99999, 'tax_category' => 'standard_15'],
            ['kind' => 'per_diem', 'expense_date' => now()->toDateString(), 'description' => 'Site stay', 'quantity' => 3],
            ['kind' => 'expense', 'expense_date' => now()->toDateString(), 'description' => 'Taxi', 'gross_amount' => 115, 'tax_category' => 'standard_15'],
        ]))->assertSessionHasNoErrors();

        $claim = ExpenseClaim::with('items')->firstOrFail();
        [$km, $days, $taxi] = $claim->items->all();
        $this->assertEquals(60.0, (float) $km->gross_amount);
        $this->assertEquals(0.5, (float) $km->unit_rate);
        $this->assertSame('exempt', $km->tax_category);
        $this->assertEquals(450.0, (float) $days->gross_amount);
        $this->assertEquals(115.0, (float) $taxi->gross_amount);
        $this->assertNull($taxi->quantity);
        $this->assertEquals(625.0, (float) $claim->total);

        $this->get(route('app.expense-claims.show', $claim))->assertOk()->assertSee('120 km × 0.50')->assertSee('3 days × 150.00');
    }

    public function test_approval_books_allowances_without_vat(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->claim([
            ['kind' => 'mileage', 'expense_date' => now()->toDateString(), 'description' => 'Trip', 'quantity' => 200],
        ]));
        $claim = ExpenseClaim::firstOrFail();
        $this->post(route('app.expense-claims.submit', $claim));

        $this->actingAs($this->owner)->post(route('app.expense-claims.approve', $claim))->assertSessionHasNoErrors();

        $expense = Expense::firstOrFail();
        $this->assertEquals(100.0, (float) $expense->gross_amount);
        $this->assertEquals(0.0, (float) $expense->vat_amount);
        $this->assertSame(1, JournalEntry::where('source_type', 'expense')->count());
    }

    public function test_kinds_are_refused_when_the_rate_is_not_configured_or_the_quantity_is_missing(): void
    {
        $this->company->update(['mileage_rate' => null]);

        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->claim([
            ['kind' => 'mileage', 'expense_date' => now()->toDateString(), 'description' => 'Trip', 'quantity' => 10],
        ]))->assertSessionHasErrors('items.0.kind');

        $this->post(route('app.expense-claims.store'), $this->claim([
            ['kind' => 'per_diem', 'expense_date' => now()->toDateString(), 'description' => 'Stay'],
        ]))->assertSessionHasErrors('items.0.quantity');

        $this->post(route('app.expense-claims.store'), $this->claim([
            ['kind' => 'expense', 'expense_date' => now()->toDateString(), 'description' => 'Taxi'],
        ]))->assertSessionHasErrors('items.0.gross_amount');

        $this->assertSame(0, ExpenseClaim::count());
    }

    public function test_form_offers_only_the_configured_kinds_and_settings_save_the_rates(): void
    {
        $this->actingAs($this->staff)->get(route('app.expense-claims.create'))->assertOk()->assertSee('Per diem')->assertSee('Mileage');

        $this->company->update(['mileage_rate' => null, 'per_diem_rate' => null]);
        $this->actingAs($this->staff->fresh())->get(route('app.expense-claims.create'))->assertOk()->assertDontSee('Km / days');

        $base = ['name' => $this->company->name, 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up'];
        $this->actingAs($this->owner)->put(route('app.settings.update'), $base + ['mileage_rate' => 0.75, 'per_diem_rate' => 200])->assertSessionHasNoErrors();
        $this->assertEquals(0.75, (float) $this->company->fresh()->mileage_rate);
    }
}
