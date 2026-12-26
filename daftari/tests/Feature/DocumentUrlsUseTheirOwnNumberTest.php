<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "https://invoices.dynamic.com.sa/app/bills/21 look it shows 21 i need
 * it shows ... here my voucher number is 12 and the id is showing 21" —
 * every document-style model (Invoice, Bill, ReceiptVoucher, FixedAsset,
 * JournalEntry, and more — see each model's own getRouteKeyName())
 * routes by its own user-facing number now, not the internal id, both
 * when a URL is generated (route($name, $model) in a view) and when one
 * is visited.
 */
class DocumentUrlsUseTheirOwnNumberTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Numbering Co.', 'slug' => 'numbering-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_an_invoice_url_is_generated_and_resolved_by_its_own_number_not_its_id(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'A Client']);
        $invoice = Invoice::create([
            'company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => 'INV-00042',
            'type' => 'standard', 'status' => 'draft', 'issue_date' => now()->toDateString(), 'currency' => 'SAR',
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);

        $url = route('app.invoices.show', $invoice);

        $this->assertStringContainsString('/app/invoices/INV-00042', $url);
        $this->assertStringNotContainsString('/app/invoices/'.$invoice->id, $url);
        $this->actingAs($owner)->get($url)->assertOk();
        // The old id-based address no longer resolves to anything.
        $this->actingAs($owner)->get('/app/invoices/'.$invoice->id)->assertNotFound();
    }

    public function test_a_bill_url_is_generated_and_resolved_by_its_own_number(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'A Supplier']);
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-00012',
            'status' => 'draft', 'bill_date' => now()->toDateString(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'Line', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 115]);

        $url = route('app.bills.show', $bill);

        $this->assertStringContainsString('/app/bills/BILL-00012', $url);
        $this->actingAs($owner)->get($url)->assertOk();
    }

    public function test_a_second_companys_bill_with_the_same_number_is_never_reachable_from_the_wrong_session(): void
    {
        $ownerA = $this->makeOwner();
        $supplierA = Supplier::create(['company_id' => $ownerA->company_id, 'name' => 'Supplier A']);
        $billA = Bill::create([
            'company_id' => $ownerA->company_id, 'supplier_id' => $supplierA->id, 'bill_number' => 'BILL-00001',
            'status' => 'draft', 'bill_date' => now()->toDateString(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);

        $ownerB = $this->makeOwner();
        $supplierB = Supplier::create(['company_id' => $ownerB->company_id, 'name' => 'Supplier B']);
        // Same bill_number, a different company — the unique index only
        // ever enforces this per company, by design.
        Bill::create([
            'company_id' => $ownerB->company_id, 'supplier_id' => $supplierB->id, 'bill_number' => 'BILL-00001',
            'status' => 'draft', 'bill_date' => now()->toDateString(), 'subtotal' => 200, 'vat_total' => 30, 'total' => 230,
        ]);

        // Owner B's session must resolve "BILL-00001" to OWN company's
        // row, never bleed into owner A's — BelongsToCompany's own global
        // scope is what guarantees this, same as before this change.
        $response = $this->actingAs($ownerB)->get(route('app.bills.show', $billA));
        $response->assertOk();
        $response->assertDontSee((string) $billA->total, false);
    }

    public function test_a_receipt_voucher_url_uses_its_voucher_number(): void
    {
        $owner = $this->makeOwner();
        $bankAccount = BankAccount::create(['company_id' => $owner->company_id, 'name' => 'Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $voucher = ReceiptVoucher::create([
            'company_id' => $owner->company_id, 'bank_account_id' => $bankAccount->id, 'voucher_number' => 'RV-00007',
            'date' => now()->toDateString(), 'payer_name' => 'A Client', 'amount' => 500, 'status' => 'issued',
        ]);

        $url = route('app.receipt-vouchers.show', $voucher);

        $this->assertStringContainsString('/app/receipt-vouchers/RV-00007', $url);
        $this->actingAs($owner)->get($url)->assertOk();
    }

    public function test_a_fixed_asset_url_uses_its_sequential_asset_code(): void
    {
        $owner = $this->makeOwner();
        $asset = FixedAsset::create(['company_id' => $owner->company_id, 'name' => 'Laptop', 'acquisition_date' => now()->toDateString(), 'acquisition_cost' => 1000, 'useful_life_years' => 5]);

        $url = route('app.fixed-assets.show', $asset);

        $this->assertStringContainsString('/fixed-assets/AST-000001', $url);
        $this->actingAs($owner)->get($url)->assertOk();
    }

    public function test_a_journal_entrys_source_document_link_points_at_the_bill_by_its_number(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'A Supplier']);
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-00099',
            'status' => 'draft', 'bill_date' => now()->toDateString(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);
        $entry = JournalEntry::create([
            'company_id' => $owner->company_id, 'entry_number' => 'JE-00001', 'entry_date' => now()->toDateString(),
            'source_type' => 'bill', 'source_id' => $bill->id, 'description' => 'Bill posting',
        ]);

        $link = $entry->sourceDocumentLink();

        $this->assertNotNull($link);
        $this->assertStringContainsString('/app/bills/BILL-00099', $link['url']);
    }
}
