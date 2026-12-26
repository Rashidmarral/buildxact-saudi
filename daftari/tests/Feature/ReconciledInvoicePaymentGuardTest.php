<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\InventoryCostLayer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciledInvoicePaymentGuardTest extends TestCase
{
    use RefreshDatabase;

    private function setup2(string $costing = 'standard'): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'inventory_costing_method' => $costing]);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);

        $wh = Warehouse::create(['company_id' => $c->id, 'code' => 'MAIN', 'name' => 'Main', 'is_default' => true]);
        $item = Item::create(['company_id' => $c->id, 'name' => 'Widget', 'sku' => 'W1', 'unit_price' => 100, 'purchase_price' => 60, 'vat_rate' => 15, 'track_inventory' => true, 'is_active' => true]);
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $wh->id, 'quantity' => 7]); // 10 sold, 3 left… set below

        $client = Client::create(['company_id' => $c->id, 'name' => 'Cl', 'email' => 'a@example.com']);
        $invoice = Invoice::create([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'status' => 'sent', 'type' => 'standard',
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(10)->toDateString(), 'warehouse_id' => $wh->id, 'stock_deducted' => true,
        ]);
        $line = new InvoiceItem(['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 3, 'unit_price' => 100, 'vat_rate' => 15, 'sort_order' => 0]);
        $line->recalculate();
        $invoice->items()->save($line);
        $invoice->recalculateTotals();
        app(LedgerPostingService::class)->postInvoiceIssued($invoice->fresh());

        return [$c, $u, $invoice->fresh(), $line, $item, $wh];
    }

    public function test_an_invoice_payment_in_a_completed_reconciliation_cannot_be_deleted(): void
    {
        [$c, $u, $invoice] = $this->setup2();
        $this->actingAs($u->fresh());
        $this->post(route('app.invoices.payments.store', $invoice), ['amount' => 100, 'paid_at' => now()->toDateString(), 'method' => 'cash'])->assertSessionDoesntHaveErrors();
        $payment = $invoice->invoicePayments()->first();
        $bank = \App\Models\BankAccount::create(['company_id' => $c->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $rec = \App\Models\BankReconciliation::create(['company_id' => $c->id, 'bank_account_id' => $bank->id, 'statement_date' => now()->toDateString(), 'statement_ending_balance' => 0, 'status' => 'completed', 'created_by' => $u->id]);
        \App\Models\BankStatementLine::create(['company_id' => $c->id, 'bank_reconciliation_id' => $rec->id, 'date' => now()->toDateString(), 'description' => 'Deposit', 'amount' => 100, 'matched_type' => 'invoice_payment', 'matched_id' => $payment->id]);

        $this->delete(route('app.invoices.payments.destroy', [$invoice, $payment]))->assertSessionHasErrors('payment');

        $this->assertSame(1, $invoice->invoicePayments()->count());

        $rec->update(['status' => 'in_progress']);
        $this->delete(route('app.invoices.payments.destroy', [$invoice, $payment]))->assertSessionDoesntHaveErrors();
        $this->assertSame(0, $invoice->invoicePayments()->count());
    }
}
