<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierPaymentTermsTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(?int $terms): array
    {
        $company = Company::create(['name' => 'Terms Co.', 'slug' => 'tc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup', 'supplier_code' => 'S1', 'is_resident' => true, 'payment_terms_days' => $terms]);
        $this->actingAs($owner);

        return [$company, $owner, $supplier];
    }

    private function bill(Supplier $supplier, array $extra = [])
    {
        return $this->post(route('app.bills.store'), $extra + [
            'supplier_id' => $supplier->id, 'bill_date' => '2026-03-01',
            'items' => [['description' => 'Goods', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]],
        ]);
    }

    public function test_the_supplier_form_saves_payment_terms(): void
    {
        [, , $supplier] = $this->setUpAll(null);

        $this->put(route('app.suppliers.update', $supplier), ['type' => 'company', 'name' => 'Sup', 'payment_terms_days' => 45, 'is_resident' => 1])->assertSessionDoesntHaveErrors();
        $this->assertSame(45, $supplier->fresh()->payment_terms_days);

        $this->put(route('app.suppliers.update', $supplier), ['type' => 'company', 'name' => 'Sup', 'payment_terms_days' => 400, 'is_resident' => 1])->assertSessionHasErrors('payment_terms_days');
    }

    public function test_a_bill_without_a_due_date_uses_the_suppliers_terms(): void
    {
        [, , $supplier] = $this->setUpAll(45);
        $this->bill($supplier)->assertSessionDoesntHaveErrors();

        $this->assertSame('2026-04-15', Bill::firstOrFail()->due_date->toDateString());
    }

    public function test_a_due_date_typed_on_the_bill_wins_over_the_terms(): void
    {
        [, , $supplier] = $this->setUpAll(45);
        $this->bill($supplier, ['due_date' => '2026-03-10'])->assertSessionDoesntHaveErrors();

        $this->assertSame('2026-03-10', Bill::firstOrFail()->due_date->toDateString());
    }

    public function test_a_supplier_without_terms_leaves_the_due_date_empty(): void
    {
        [, , $supplier] = $this->setUpAll(null);
        $this->bill($supplier)->assertSessionDoesntHaveErrors();

        $this->assertNull(Bill::firstOrFail()->due_date);
    }

    public function test_the_bill_form_hands_the_terms_to_the_page(): void
    {
        [, , $supplier] = $this->setUpAll(60);

        $this->get(route('app.bills.create'))->assertOk()->assertSee('data-terms-days="60"', false);
    }
}
