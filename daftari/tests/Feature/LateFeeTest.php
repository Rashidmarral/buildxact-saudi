<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LateFeeTest extends TestCase
{
    use RefreshDatabase;

    private function overdue(array $companyExtra, int $daysOverdue = 10, float $price = 1000): Invoice
    {
        $company = Company::create(['name' => 'LF Co.', 'slug' => 'lf-'.uniqid(), 'currency' => 'SAR', 'status' => 'active'] + $companyExtra);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Slow Payer']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $company->nextInvoiceNumber(), 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now()->subDays($daysOverdue + 30), 'due_date' => now()->subDays($daysOverdue), 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'Work', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 15, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->recalculateTotals();

        return $invoice->fresh();
    }

    public function test_a_percent_fee_draft_is_raised_once_after_the_grace_period(): void
    {
        $invoice = $this->overdue(['late_fee_enabled' => true, 'late_fee_type' => 'percent', 'late_fee_value' => 2, 'late_fee_grace_days' => 5]);
        $this->artisan('invoices:apply-late-fees')->assertSuccessful();
        $this->artisan('invoices:apply-late-fees')->assertSuccessful();

        $fee = Invoice::withoutGlobalScopes()->where('late_fee_for_invoice_id', $invoice->id)->get();
        $this->assertCount(1, $fee);
        $this->assertSame('draft', $fee->first()->status);
        $this->assertSame(23.0, round((float) $fee->first()->subtotal, 2)); // 2% of 1150 balance
        $this->assertSame($fee->first()->id, $invoice->fresh()->late_fee_invoice_id);
        // a fee invoice never earns a fee of its own
        $fee->first()->update(['status' => 'sent', 'due_date' => now()->subDays(30)]);
        $this->artisan('invoices:apply-late-fees');
        $this->assertSame(1, Invoice::withoutGlobalScopes()->whereNotNull('late_fee_for_invoice_id')->count());
    }

    public function test_within_grace_or_disabled_or_paid_raises_nothing(): void
    {
        $this->overdue(['late_fee_enabled' => true, 'late_fee_type' => 'fixed', 'late_fee_value' => 50, 'late_fee_grace_days' => 15], 10);
        $this->overdue(['late_fee_enabled' => false, 'late_fee_type' => 'fixed', 'late_fee_value' => 50]);
        $paid = $this->overdue(['late_fee_enabled' => true, 'late_fee_type' => 'fixed', 'late_fee_value' => 50]);
        $paid->update(['amount_paid' => $paid->total]);

        $this->artisan('invoices:apply-late-fees')->assertSuccessful();
        $this->assertSame(0, Invoice::withoutGlobalScopes()->whereNotNull('late_fee_for_invoice_id')->count());
    }

    public function test_fixed_fee_amount(): void
    {
        $invoice = $this->overdue(['late_fee_enabled' => true, 'late_fee_type' => 'fixed', 'late_fee_value' => 50]);
        $this->artisan('invoices:apply-late-fees');
        $fee = Invoice::withoutGlobalScopes()->where('late_fee_for_invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(50.0, round((float) $fee->subtotal, 2));
        $this->assertSame(57.5, round((float) $fee->total, 2));
    }

    public function test_settings_screen_saves_late_fee_options_and_tolerates_blanks(): void
    {
        $company = Company::create(['name' => 'S Co.', 'slug' => 's-'.uniqid(), 'currency' => 'SAR', 'status' => 'active']);
        $owner = \App\Models\User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $base = ['name' => 'S Co.', 'invoice_prefix' => 'INV', 'primary_customer_type' => 'mixed', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up'];

        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['late_fee_enabled' => '1', 'late_fee_type' => 'percent', 'late_fee_value' => '1.5', 'late_fee_grace_days' => 7, 'late_fee_vat_rate' => 15])->assertSessionDoesntHaveErrors();
        $fresh = $company->fresh();
        $this->assertTrue($fresh->late_fee_enabled);
        $this->assertSame('percent', $fresh->late_fee_type);
        $this->assertSame(7, (int) $fresh->late_fee_grace_days);

        $this->put(route('app.settings.update'), $base + ['late_fee_enabled' => '0', 'late_fee_value' => ''])->assertSessionDoesntHaveErrors();
        $this->assertFalse($company->fresh()->late_fee_enabled);
    }
}
