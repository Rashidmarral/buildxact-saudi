<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Purchases\SupplierReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class SupplierReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function setupSupplier(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Acme']);

        return [$company, $owner, $supplier];
    }

    private function bill(Company $company, Supplier $supplier, string $number, string $date, float $total, ?string $supplierRef = null): Bill
    {
        return Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $number, 'supplier_reference' => $supplierRef, 'status' => 'posted', 'bill_date' => $date, 'due_date' => $date, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'currency' => 'SAR']);
    }

    public function test_matches_differences_and_one_sided_lines_add_up_to_the_net_difference(): void
    {
        [$company, , $supplier] = $this->setupSupplier();
        $b1 = $this->bill($company, $supplier, 'BILL-1', '2026-11-03', 1150, 'INV-1042');
        $this->bill($company, $supplier, 'BILL-2', '2026-11-10', 500, 'INV-1050');   // they billed 520
        $this->bill($company, $supplier, 'BILL-3', '2026-11-12', 200, 'INV-1060');   // not on their statement
        BillPayment::create(['bill_id' => $b1->id, 'amount' => 1150, 'paid_at' => '2026-11-20', 'method' => 'bank', 'reference' => 'PAY-883']);

        $rows = [
            ['date' => '2026-11-03', 'reference' => 'INV-1042', 'description' => '', 'debit' => '1,150.00', 'credit' => ''],
            ['date' => '2026-11-10', 'reference' => 'INV-1050', 'description' => '', 'debit' => '520.00', 'credit' => ''],
            ['date' => '2026-11-18', 'reference' => 'INV-1099', 'description' => 'Bill you never recorded', 'debit' => '300.00', 'credit' => ''],
            ['date' => '2026-11-21', 'reference' => 'RCPT-1', 'description' => '', 'debit' => '', 'credit' => '1150.00'],  // matched by amount + date
        ];

        $r = app(SupplierReconciliationService::class)->reconcile($supplier, $rows);

        $this->assertCount(2, $r['matched']);
        $this->assertCount(1, $r['differences']);
        $this->assertSame(20.0, $r['differences'][0]['difference']);
        $this->assertCount(1, $r['their_only']);
        $this->assertSame(300.0, $r['their_only'][0]['amount']);
        $this->assertCount(1, $r['ours_only']);
        $this->assertSame(200.0, $r['ours_only'][0]['amount']);
        // 520+300+1150-1150 = 820 vs 1150+500+200-1150 = 700 -> 120 = 20 + 300 - 200
        $this->assertSame(120.0, $r['net_difference']);
        $this->assertSame($r['net_difference'], $r['explained']);
    }

    public function test_a_line_is_never_matched_twice_and_bad_rows_are_reported(): void
    {
        [$company, , $supplier] = $this->setupSupplier();
        $this->bill($company, $supplier, 'BILL-1', '2026-11-03', 100);
        $rows = [
            ['date' => '2026-11-03', 'reference' => 'X', 'debit' => '100', 'credit' => ''],
            ['date' => '2026-11-04', 'reference' => 'Y', 'debit' => '100', 'credit' => ''],
            ['date' => 'not a date', 'reference' => 'Z', 'debit' => '5', 'credit' => ''],
            ['date' => '2026-11-05', 'reference' => 'W', 'debit' => '', 'credit' => ''],
        ];

        $r = app(SupplierReconciliationService::class)->reconcile($supplier, $rows);

        $this->assertCount(1, $r['matched']);
        $this->assertCount(1, $r['their_only']);
        $this->assertCount(2, $r['errors']);
    }

    public function test_closing_balance_is_compared_and_drafts_and_other_suppliers_are_ignored(): void
    {
        [$company, , $supplier] = $this->setupSupplier();
        $other = Supplier::create(['company_id' => $company->id, 'name' => 'Other']);
        $this->bill($company, $supplier, 'BILL-1', '2026-10-01', 400);   // opening
        $this->bill($company, $supplier, 'BILL-2', '2026-11-05', 100);
        $this->bill($company, $other, 'BILL-9', '2026-11-05', 9999);
        Bill::where('bill_number', 'BILL-2')->update(['status' => 'draft']);

        $r = app(SupplierReconciliationService::class)->reconcile(
            $supplier,
            [['date' => '2026-11-20', 'reference' => 'A', 'debit' => '50', 'credit' => '']],
            \Illuminate\Support\Carbon::parse('2026-11-01'),
            \Illuminate\Support\Carbon::parse('2026-11-30'),
            450.0,
        );

        $this->assertSame(400.0, $r['ours_opening']);
        $this->assertSame(400.0, $r['ours_closing']);
        $this->assertSame(50.0, $r['closing_difference']);
    }

    public function test_upload_through_the_page_and_company_isolation(): void
    {
        [$company, $owner, $supplier] = $this->setupSupplier();
        $this->bill($company, $supplier, 'BILL-1', '2026-11-03', 100, 'INV-7');
        $csv = UploadedFile::fake()->createWithContent('s.csv', "date,reference,description,debit,credit\n2026-11-03,INV-7,,100,\n2026-11-09,INV-8,,40,\n");

        $this->actingAs($owner)->get(route('app.suppliers.reconcile'))->assertOk()->assertSee('Reconcile supplier statement');
        $this->actingAs($owner)->post(route('app.suppliers.reconcile.run'), ['supplier_id' => $supplier->id, 'file' => $csv])
            ->assertOk()->assertSee('INV-8')->assertSee('On their statement but not in your books');

        [, , $foreign] = $this->setupSupplier();
        $csv2 = UploadedFile::fake()->createWithContent('s.csv', "date,reference,debit,credit\n2026-11-03,X,1,\n");
        $this->actingAs($owner)->post(route('app.suppliers.reconcile.run'), ['supplier_id' => $foreign->id, 'file' => $csv2])->assertNotFound();
    }
}
