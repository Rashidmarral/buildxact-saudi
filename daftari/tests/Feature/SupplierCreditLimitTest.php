<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierCreditLimitTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(float $limit): array
    {
        $company = Company::create(['name' => 'SL Co.', 'slug' => 'sl-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Vendor', 'type' => 'company', 'credit_limit' => $limit]);

        return [$company, $owner, $supplier];
    }

    private function bill(User $owner, Supplier $supplier, float $price)
    {
        return $this->actingAs($owner)->post(route('app.bills.store'), [
            'supplier_id' => $supplier->id, 'bill_date' => now()->toDateString(), 'post_immediately' => '1',
            'items' => [['description' => 'Goods', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0]],
        ]);
    }

    public function test_posting_a_bill_over_the_limit_warns_but_still_posts(): void
    {
        [, $owner, $supplier] = $this->setUpAll(1000);

        $this->bill($owner, $supplier, 600)->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Heads up', (string) session('status'));
        $this->assertSame(600.0, $supplier->fresh()->payableExposure());

        $this->bill($owner, $supplier, 700)->assertSessionHasNoErrors();
        $this->assertStringContainsString('Heads up', (string) session('status'));
        $this->assertSame(2, \App\Models\Bill::where('status', 'posted')->count());
    }

    public function test_no_limit_means_no_warning_and_limit_is_editable(): void
    {
        [, $owner, $supplier] = $this->setUpAll(0);
        $this->bill($owner, $supplier, 5000);
        $this->assertStringNotContainsString('Heads up', (string) session('status'));

        $this->put(route('app.suppliers.update', $supplier), ['supplier_code' => $supplier->supplier_code, 'type' => 'company', 'name' => 'Vendor', 'credit_limit' => 2500])->assertSessionHasNoErrors();
        $this->assertSame('2500.00', (string) $supplier->fresh()->credit_limit);
    }
}
