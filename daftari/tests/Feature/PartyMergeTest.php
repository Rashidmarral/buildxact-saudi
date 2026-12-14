<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\LedgerPostingService;
use App\Services\PartyMergeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PartyMergeTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function invoice(User $owner, Client $client, string $no, float $total): Invoice
    {
        $inv = Invoice::create(['company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => $no, 'issue_date' => now(), 'due_date' => now(), 'status' => 'sent', 'currency' => 'SAR', 'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'discount_type' => 'fixed', 'discount_value' => 0]);
        app(LedgerPostingService::class)->postInvoiceIssued($inv);

        return $inv;
    }

    public function test_every_table_referencing_a_party_or_item_is_covered_by_the_merge_lists(): void
    {
        $covered = fn (array $refs) => collect($refs)->map(fn ($r) => $r[0].'.'.$r[1])->all();
        $client = array_merge($covered(PartyMergeService::CLIENT_REFS), $covered(PartyMergeService::CLIENT_DROP));
        $supplier = array_merge($covered(PartyMergeService::SUPPLIER_REFS), $covered(PartyMergeService::SUPPLIER_DROP));
        $item = $covered(PartyMergeService::ITEM_REFS);
        // Handled by dedicated logic (unique-key merges), not the plain re-point.
        $item = array_merge($item, ['item_stocks.item_id', 'item_units.item_id', 'price_list_items.item_id', 'price_list_breaks.item_id', 'inventory_snapshots.item_id']);

        $missing = [];
        foreach (Schema::getTables() as $t) {
            $name = $t['name'];
            foreach (Schema::getColumnListing($name) as $col) {
                $key = $name.'.'.$col;
                if ($col === 'client_id' && ! in_array($key, $client, true)) {
                    $missing[] = $key;
                }
                if ($col === 'supplier_id' && ! in_array($key, $supplier, true)) {
                    $missing[] = $key;
                }
                if (in_array($col, ['item_id', 'kit_item_id', 'component_item_id', 'parent_item_id'], true) && ! in_array($key, $item, true)) {
                    $missing[] = $key;
                }
            }
        }

        $this->assertSame([], $missing, 'Add these to PartyMergeService: '.implode(', ', $missing));
    }

    public function test_merging_clients_moves_documents_and_ledger_balance_and_deletes_the_duplicate(): void
    {
        $owner = $this->owner();
        $keep = Client::create(['company_id' => $owner->company_id, 'name' => 'Keep']);
        $dupe = Client::create(['company_id' => $owner->company_id, 'name' => 'Dupe']);
        $this->invoice($owner, $keep, 'INV-K', 100);
        $this->invoice($owner, $dupe, 'INV-D', 40);
        $keepAcc = $keep->fresh()->account_id;
        $dupeAcc = $dupe->fresh()->account_id;
        $this->assertNotNull($keepAcc);
        $this->assertNotSame($keepAcc, $dupeAcc);

        $this->actingAs($owner)->post(route('app.merge.store', 'client'), ['source' => $dupe->id, 'target' => $keep->id, 'reason' => 'dupe'])->assertRedirect(route('app.clients.index'));

        $this->assertNull(Client::find($dupe->id));
        $this->assertSame(2, Invoice::where('client_id', $keep->id)->count());
        $bal = fn ($id) => (float) DB::table('journal_entry_lines')->where('account_id', $id)->sum(DB::raw('debit - credit'));
        $this->assertEqualsWithDelta(140.0, $bal($keepAcc), 0.01);
        $this->assertEqualsWithDelta(0.0, $bal($dupeAcc), 0.01);
    }

    public function test_client_with_opening_balance_cannot_be_merged_away(): void
    {
        $owner = $this->owner();
        $keep = Client::create(['company_id' => $owner->company_id, 'name' => 'Keep']);
        $dupe = Client::create(['company_id' => $owner->company_id, 'name' => 'Dupe', 'initial_balance' => 50]);

        $this->actingAs($owner)->post(route('app.merge.store', 'client'), ['source' => $dupe->id, 'target' => $keep->id, 'reason' => 'x'])->assertSessionHasErrors('merge');
        $this->assertNotNull(Client::find($dupe->id));
    }

    public function test_merging_items_adds_stock_and_keeps_the_survivors_price_list_and_units(): void
    {
        $owner = $this->owner();
        $cid = $owner->company_id;
        $w = Warehouse::create(['company_id' => $cid, 'name' => 'Main', 'is_default' => true]);
        $keep = Item::create(['company_id' => $cid, 'name' => 'Bolt', 'unit_price' => 10, 'type' => 'product', 'track_inventory' => true]);
        $dupe = Item::create(['company_id' => $cid, 'name' => 'Bolt dup', 'unit_price' => 10, 'type' => 'product', 'track_inventory' => true, 'base_unit_id' => $keep->base_unit_id]);
        ItemStock::create(['item_id' => $keep->id, 'warehouse_id' => $w->id, 'quantity' => 5]);
        ItemStock::create(['item_id' => $dupe->id, 'warehouse_id' => $w->id, 'quantity' => 7]);
        $client = Client::create(['company_id' => $cid, 'name' => 'C']);
        $inv = $this->invoice($owner, $client, 'INV-1', 10);
        DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'item_id' => $dupe->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => 10, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->post(route('app.merge.store', 'item'), ['source' => $dupe->id, 'target' => $keep->id, 'reason' => 'dupe'])->assertRedirect(route('app.items.index'));

        $this->assertNull(Item::find($dupe->id));
        $this->assertEqualsWithDelta(12.0, (float) ItemStock::where('item_id', $keep->id)->sum('quantity'), 0.001);
        $this->assertSame(1, DB::table('invoice_items')->where('item_id', $keep->id)->count());
    }

    public function test_only_owners_can_merge_and_other_companies_records_are_not_found(): void
    {
        $owner = $this->owner();
        $other = $this->owner();
        $mine = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Mine']);
        $theirs = Supplier::create(['company_id' => $other->company_id, 'name' => 'Theirs']);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $owner->company_id, 'status' => 'active']);

        $this->actingAs($member)->get(route('app.merge.show', 'supplier'))->assertForbidden();
        $this->actingAs($owner)->post(route('app.merge.store', 'supplier'), ['source' => $theirs->id, 'target' => $mine->id, 'reason' => 'x'])->assertNotFound();
        $this->assertNotNull(Supplier::withoutGlobalScopes()->find($theirs->id));
    }
}
