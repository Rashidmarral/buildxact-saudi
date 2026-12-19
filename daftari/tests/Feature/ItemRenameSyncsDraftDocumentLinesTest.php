<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\User;
use App\Models\ZatcaInvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "if i update name or description of an item it should be implemented
 * or updated in quotation or invoice" — scoped to still-editable draft
 * documents only. An already-sent/issued document keeps its frozen
 * snapshot (see ItemNameSnapshotFreezeTest) exactly as before; this test
 * locks in the new, opposite behaviour for the draft case.
 */
class ItemRenameSyncsDraftDocumentLinesTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Rename Sync Co.', 'slug' => 'renamesync-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function itemPayload(Item $item, array $overrides = []): array
    {
        return array_merge([
            'name' => $item->name, 'name_ar' => $item->name_ar, 'description' => $item->description,
            'item_type' => $item->item_type, 'unit_price' => $item->unit_price, 'vat_rate' => $item->vat_rate,
        ], $overrides);
    }

    public function test_renaming_an_item_updates_a_matching_line_on_a_draft_invoice(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Test Client']);
        $item = Item::create(['company_id' => $owner->company_id, 'name' => 'Steel Beam', 'name_ar' => 'عارضة', 'description' => 'Grade A', 'item_type' => 'physical', 'unit_price' => 100, 'vat_rate' => 15]);

        $this->actingAs($owner)->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(),
            'items' => [['item_id' => $item->id, 'description' => 'Steel Beam', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $invoice = Invoice::latest('id')->first();
        $this->assertSame('draft', $invoice->status);
        $line = $invoice->items()->first();

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->itemPayload($item, [
            'name' => 'Structural Steel Beam', 'name_ar' => 'عارضة فولاذية إنشائية', 'description' => 'Grade A+',
        ]))->assertSessionDoesntHaveErrors();

        $line->refresh();
        $this->assertSame('Structural Steel Beam', $line->description);
        $this->assertSame('عارضة فولاذية إنشائية', $line->name_ar);
        $this->assertSame('Grade A+', $line->item_description);
    }

    public function test_renaming_an_item_never_touches_an_already_sent_invoice(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Test Client']);
        $item = Item::create(['company_id' => $owner->company_id, 'name' => 'Paint Can', 'item_type' => 'physical', 'unit_price' => 40, 'vat_rate' => 15]);

        $this->actingAs($owner)->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(), 'send_immediately' => '1',
            'items' => [['item_id' => $item->id, 'description' => 'Paint Can', 'quantity' => 1, 'unit_price' => 40, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $invoice = Invoice::latest('id')->first();
        $this->assertSame('sent', $invoice->status);
        $line = $invoice->items()->first();

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->itemPayload($item, [
            'name' => 'Renamed Paint Can',
        ]))->assertSessionDoesntHaveErrors();

        $this->assertSame('Paint Can', $line->fresh()->description);
    }

    public function test_renaming_an_item_never_touches_a_draft_invoice_that_is_already_zatca_locked(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Test Client']);
        $item = Item::create(['company_id' => $owner->company_id, 'name' => 'Cable Drum', 'item_type' => 'physical', 'unit_price' => 60, 'vat_rate' => 15]);

        $this->actingAs($owner)->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(),
            'items' => [['item_id' => $item->id, 'description' => 'Cable Drum', 'quantity' => 1, 'unit_price' => 60, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $invoice = Invoice::latest('id')->first();
        $this->assertSame('draft', $invoice->status);
        $line = $invoice->items()->first();
        ZatcaInvoiceLog::create([
            'company_id' => $owner->company_id, 'invoice_id' => $invoice->id,
            'environment' => 'production', 'invoice_type' => 'b2b', 'direction' => 'clearance', 'status' => 'cleared',
            'request_uuid' => (string) Str::uuid(),
        ]);

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->itemPayload($item, [
            'name' => 'Renamed Cable Drum',
        ]))->assertSessionDoesntHaveErrors();

        $this->assertSame('Cable Drum', $line->fresh()->description);
    }

    public function test_renaming_an_item_updates_a_matching_line_on_a_draft_quotation(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Test Client']);
        $item = Item::create(['company_id' => $owner->company_id, 'name' => 'Cement Bag', 'item_type' => 'physical', 'unit_price' => 20, 'vat_rate' => 15]);

        $this->actingAs($owner)->post(route('app.quotations.store'), [
            'client_id' => $client->id, 'type' => 'quotation', 'issue_date' => now()->toDateString(), 'expiry_date' => now()->addDays(30)->toDateString(),
            'items' => [['item_id' => $item->id, 'description' => 'Cement Bag', 'quantity' => 1, 'unit_price' => 20, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $quotation = Quotation::latest('id')->first();
        $this->assertSame('draft', $quotation->status);
        $line = $quotation->items()->first();

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->itemPayload($item, [
            'name' => 'Premium Cement Bag',
        ]))->assertSessionDoesntHaveErrors();

        $this->assertSame('Premium Cement Bag', $line->fresh()->description);
    }

    public function test_renaming_an_item_never_touches_an_already_issued_quotation(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Test Client']);
        $item = Item::create(['company_id' => $owner->company_id, 'name' => 'Sand Bag', 'item_type' => 'physical', 'unit_price' => 10, 'vat_rate' => 15]);

        $this->actingAs($owner)->post(route('app.quotations.store'), [
            'client_id' => $client->id, 'type' => 'quotation', 'issue_date' => now()->toDateString(), 'expiry_date' => now()->addDays(30)->toDateString(),
            'items' => [['item_id' => $item->id, 'description' => 'Sand Bag', 'quantity' => 1, 'unit_price' => 10, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $quotation = Quotation::latest('id')->first();
        $line = $quotation->items()->first();

        $this->actingAs($owner)->post(route('app.quotations.send', $quotation))->assertSessionDoesntHaveErrors();
        $this->assertSame('issued', $quotation->fresh()->status);

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->itemPayload($item, [
            'name' => 'Renamed Sand Bag',
        ]))->assertSessionDoesntHaveErrors();

        $this->assertSame('Sand Bag', $line->fresh()->description);
    }

    public function test_leaving_the_name_name_ar_and_description_unchanged_never_touches_any_line(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Test Client']);
        $item = Item::create(['company_id' => $owner->company_id, 'name' => 'Brick', 'item_type' => 'physical', 'unit_price' => 5, 'vat_rate' => 15]);

        $this->actingAs($owner)->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(),
            'items' => [['item_id' => $item->id, 'description' => 'Brick (custom text)', 'quantity' => 1, 'unit_price' => 5, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $line = Invoice::latest('id')->first()->items()->first();

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->itemPayload($item, [
            'unit_price' => 7,
        ]))->assertSessionDoesntHaveErrors();

        // Only name/name_ar/description changing triggers a resync — an
        // unrelated field change (price here) must never touch the line,
        // which also means a line whose text was manually customized away
        // from the item's own name is never clobbered by an unrelated edit.
        $this->assertSame('Brick (custom text)', $line->fresh()->description);
    }
}
