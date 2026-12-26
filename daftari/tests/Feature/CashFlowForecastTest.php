<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\RecurringBill;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Reports\CashFlowForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CashFlowForecastTest extends TestCase
{
    use RefreshDatabase;

    public function test_forecast_places_open_items_in_weeks_and_flags_a_shortfall(): void
    {
        Carbon::setTestNow('2026-03-02'); // a Monday
        $company = Company::create(['name' => 'FC Co.', 'slug' => 'fc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 1000, 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Payer']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Vendor', 'type' => 'company']);

        // overdue receivable of 500 -> week 0; receivable 300 due in week 2
        foreach ([[-3, 500], [10, 300]] as [$offset, $price]) {
            $inv = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-'.uniqid(), 'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->subDays(20), 'due_date' => now()->addDays($offset), 'currency' => 'SAR', 'exchange_rate' => 1]);
            $line = new InvoiceItem(['invoice_id' => $inv->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0, 'sort_order' => 0]);
            $line->recalculate();
            $line->save();
            $inv->recalculateTotals();
        }
        // big bill of 2500 due in week 1 -> cash goes negative
        Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'posted', 'bill_date' => now()->subDays(5), 'due_date' => now()->addDays(8), 'total' => 2500, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1]);
        // draft bill must be ignored
        Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-2', 'status' => 'draft', 'bill_date' => now(), 'due_date' => now()->addDays(3), 'total' => 9999, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1]);
        // recurring weekly bill 100 starting in 3 days (due_days 0): hits weeks 0..3 within 4 weeks
        RecurringBill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'title' => 'Weekly', 'frequency' => 'weekly', 'start_date' => now()->addDays(3), 'next_run_date' => now()->addDays(3), 'due_days' => 0, 'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 0]]]);

        $f = app(CashFlowForecastService::class)->forecast($company, 4);

        $this->assertSame(1000.0, $f['opening']);
        $this->assertSame(500.0, $f['weeks'][0]['inflow']);
        $this->assertSame(100.0, $f['weeks'][0]['outflow']);          // recurring bill only
        $this->assertSame(2600.0, $f['weeks'][1]['outflow']);         // 2500 bill + recurring 100
        $this->assertSame(300.0, $f['weeks'][1]['inflow']);           // invoice due +10 days -> week 1
        $this->assertSame(1400.0 - 2300.0, $f['weeks'][1]['closing']); // 1000+400 = 1400 after week0, then -2300
        $this->assertSame(1, $f['firstNegative']);

        $this->get(route('app.reports.cash-forecast'))->assertOk()->assertSee('Cash is projected to run out');
        Carbon::setTestNow();
    }

    public function test_page_renders_for_an_empty_company(): void
    {
        $company = Company::create(['name' => 'Empty', 'slug' => 'e-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner)->get(route('app.reports.cash-forecast', ['weeks' => 8]))->assertOk()->assertDontSee('run out');
    }
}
