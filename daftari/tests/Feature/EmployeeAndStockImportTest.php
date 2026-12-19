<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class EmployeeAndStockImportTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('f.csv', $content);
    }

    public function test_employees_import_sets_saudi_flag_numbers_and_skips_bad_rows(): void
    {
        $owner = $this->owner();
        $csv = "full_name,hire_date,basic_salary,nationality,is_saudi\n"
            ."Ahmed,2024-03-01,6000,Saudi,\n"
            ."Raj,2024-04-01,3000,Indian,\n"
            ."Override,2024-05-01,4000,Indian,yes\n"
            .",2024-05-01,1000,,\n"
            ."BadSalary,2024-05-01,abc,,\n";

        $this->actingAs($owner)->post(route('app.employees.import.store'), ['file' => $this->csv($csv)])->assertRedirect(route('app.employees.import'));

        $this->assertSame(3, Employee::count());
        $this->assertTrue(Employee::where('full_name', 'Ahmed')->first()->is_saudi);
        $this->assertFalse(Employee::where('full_name', 'Raj')->first()->is_saudi);
        $this->assertTrue(Employee::where('full_name', 'Override')->first()->is_saudi);
        $this->assertCount(3, Employee::pluck('employee_number')->unique());

        $this->actingAs($owner)->get(route('app.employees.import'))->assertOk()->assertSee('3 of 5');
    }

    public function test_opening_stock_import_increases_stock_posts_a_journal_and_reports_bad_lines(): void
    {
        $owner = $this->owner();
        $cid = $owner->company_id;
        $main = Warehouse::create(['company_id' => $cid, 'name' => 'Main', 'is_default' => true]);
        Warehouse::create(['company_id' => $cid, 'name' => 'Second']);
        $item = Item::create(['company_id' => $cid, 'name' => 'Bolt', 'sku' => 'B-1', 'unit_price' => 10, 'purchase_price' => 4, 'type' => 'product', 'track_inventory' => true]);

        $csv = "sku,warehouse,quantity\nB-1,Main,50\nB-1,,5\nNOPE,Main,1\nB-1,Missing,1\nB-1,Main,0\n";
        $this->actingAs($owner)->post(route('app.opening-stock.import.store'), ['file' => $this->csv($csv)])->assertRedirect(route('app.opening-stock.import'));

        $this->assertSame(1, StockAdjustment::count());
        $this->assertEqualsWithDelta(50.0, (float) ItemStock::where('item_id', $item->id)->where('warehouse_id', $main->id)->value('quantity'), 0.001);
        $this->assertDatabaseHas('journal_entries', ['company_id' => $cid, 'source_type' => 'stock_adjustment']);
    }
}
