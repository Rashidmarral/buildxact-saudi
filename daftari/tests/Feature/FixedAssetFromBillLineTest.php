<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "i have create a bill for fixed asset but that fixed asset not
 * showing into my asset show page" — a Bill line coded to a Fixed
 * Assets account (BillLineGlAccountOverrideTest) correctly posts the
 * cost to the ledger when the bill is posted, but never created a row
 * in the Fixed Asset Register, so it never showed up there or got a
 * depreciation run. Registering it the normal way
 * (FixedAssetController::store() -> acquire()) would double-post — the
 * Bill already did. FixedAsset::linked_bill_item_id lets it be
 * registered without posting a second entry.
 */
class FixedAssetFromBillLineTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Capex Co.', 'slug' => 'capex-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makePostedBillWithAssetLine(User $owner): BillItem
    {
        $fixedAssets = Account::where('company_id', $owner->company_id)->where('code', '1500')->firstOrFail();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Office Supplier']);

        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id,
            'bill_number' => 'BILL-FA-1', 'status' => 'draft', 'bill_date' => now()->subDays(5)->toDateString(),
            'subtotal' => 5000, 'vat_total' => 750, 'total' => 5750,
        ]);
        $item = BillItem::create([
            'bill_id' => $bill->id, 'description' => 'Office laptop', 'account_id' => $fixedAssets->id,
            'quantity' => 1, 'unit_price' => 5000, 'vat_rate' => 15, 'vat_amount' => 750, 'line_total' => 5750,
        ]);

        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        return $item->fresh();
    }

    public function test_the_bill_page_offers_to_register_the_asset_coded_line(): void
    {
        $owner = $this->makeOwner();
        $item = $this->makePostedBillWithAssetLine($owner);

        $response = $this->actingAs($owner)->get(route('app.bills.show', $item->bill));

        $response->assertOk();
        $response->assertSee('Register as Fixed Asset');
        $response->assertSee(route('app.fixed-assets.create', ['bill_item_id' => $item->id]), false);
    }

    public function test_the_create_form_is_prefilled_from_the_bill_line(): void
    {
        $owner = $this->makeOwner();
        $item = $this->makePostedBillWithAssetLine($owner);

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.create', ['bill_item_id' => $item->id]));

        $response->assertOk();
        $response->assertSee('value="Office laptop"', false);
        $response->assertSee('value="5000.00"', false);
        $response->assertSee('value="'.$item->id.'"', false);
    }

    /**
     * "here screen ask to choose financial account for payment but i
     * have already cleared that bill amount through payment voucher" —
     * whatever this field is set to is never read once the asset is
     * linked to a Bill line (acquire() skips posting an acquisition
     * entry entirely), so offering it as a live choice only invited
     * exactly this confusion.
     */
    public function test_the_create_form_hides_the_financial_account_field_when_linked_to_a_bill(): void
    {
        $owner = $this->makeOwner();
        $item = $this->makePostedBillWithAssetLine($owner);

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.create', ['bill_item_id' => $item->id]));

        $response->assertOk();
        $response->assertDontSee('name="bank_account_id"', false);
        $response->assertSee(__('How this was paid is already on the linked Bill — nothing more to choose here.'));
    }

    public function test_a_stray_financial_account_submitted_while_linked_is_ignored(): void
    {
        $owner = $this->makeOwner();
        $item = $this->makePostedBillWithAssetLine($owner);
        $bankAccount = BankAccount::create(['company_id' => $owner->company_id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $response = $this->actingAs($owner)->post(route('app.fixed-assets.store'), [
            'name' => 'Office laptop', 'acquisition_date' => now()->subDays(5)->toDateString(),
            'acquisition_cost' => 5000, 'useful_life_years' => 5, 'linked_bill_item_id' => $item->id,
            'bank_account_id' => $bankAccount->id,
        ]);

        $response->assertSessionDoesntHaveErrors();
        $asset = FixedAsset::where('company_id', $owner->company_id)->firstOrFail();
        $this->assertNull($asset->bank_account_id);
    }

    public function test_registering_the_asset_creates_the_row_without_a_second_journal_entry(): void
    {
        $owner = $this->makeOwner();
        $item = $this->makePostedBillWithAssetLine($owner);

        $response = $this->actingAs($owner)->post(route('app.fixed-assets.store'), [
            'name' => 'Office laptop', 'acquisition_date' => now()->subDays(5)->toDateString(),
            'acquisition_cost' => 5000, 'useful_life_years' => 5, 'linked_bill_item_id' => $item->id,
        ]);

        $response->assertSessionDoesntHaveErrors();
        $asset = FixedAsset::where('company_id', $owner->company_id)->firstOrFail();

        $this->assertSame($item->id, $asset->linked_bill_item_id);
        $this->assertEqualsWithDelta(5000.0, (float) $asset->acquisition_cost, 0.01);
        // Only the Bill's own posting exists — registering the asset
        // must never add a second "fixed_asset" source entry on top.
        $this->assertSame(0, JournalEntry::where('company_id', $owner->company_id)->where('source_type', 'fixed_asset')->count());
        $this->assertSame(1, JournalEntry::where('company_id', $owner->company_id)->where('source_type', 'bill')->count());
    }

    public function test_the_bill_page_now_links_to_the_registered_asset_instead_of_offering_to_register_it_again(): void
    {
        $owner = $this->makeOwner();
        $item = $this->makePostedBillWithAssetLine($owner);
        $this->actingAs($owner)->post(route('app.fixed-assets.store'), [
            'name' => 'Office laptop', 'acquisition_date' => now()->subDays(5)->toDateString(),
            'acquisition_cost' => 5000, 'useful_life_years' => 5, 'linked_bill_item_id' => $item->id,
        ])->assertSessionDoesntHaveErrors();
        $asset = FixedAsset::where('company_id', $owner->company_id)->firstOrFail();

        $response = $this->actingAs($owner)->get(route('app.bills.show', $item->bill));

        $response->assertOk();
        $response->assertSee($asset->asset_code);
        $response->assertDontSee('Register as Fixed Asset');
    }

    public function test_a_second_company_cannot_claim_another_companys_bill_line(): void
    {
        $ownerA = $this->makeOwner();
        $itemA = $this->makePostedBillWithAssetLine($ownerA);
        $ownerB = $this->makeOwner();

        $response = $this->actingAs($ownerB)->post(route('app.fixed-assets.store'), [
            'name' => 'Stolen laptop', 'acquisition_date' => now()->toDateString(),
            'acquisition_cost' => 5000, 'useful_life_years' => 5, 'linked_bill_item_id' => $itemA->id,
        ]);

        $response->assertSessionHasErrors('linked_bill_item_id');
        $this->assertSame(0, FixedAsset::where('company_id', $ownerB->company_id)->count());
    }

    public function test_editing_a_bill_linked_asset_is_blocked_in_favor_of_correcting_the_bill(): void
    {
        $owner = $this->makeOwner();
        $item = $this->makePostedBillWithAssetLine($owner);
        $this->actingAs($owner)->post(route('app.fixed-assets.store'), [
            'name' => 'Office laptop', 'acquisition_date' => now()->subDays(5)->toDateString(),
            'acquisition_cost' => 5000, 'useful_life_years' => 5, 'linked_bill_item_id' => $item->id,
        ])->assertSessionDoesntHaveErrors();
        $asset = FixedAsset::where('company_id', $owner->company_id)->firstOrFail();

        $editResponse = $this->actingAs($owner)->get(route('app.fixed-assets.edit', $asset));
        $editResponse->assertOk();
        $editResponse->assertDontSee('name="acquisition_cost"', false);

        $updateResponse = $this->actingAs($owner)->put(route('app.fixed-assets.update', $asset), [
            'name' => 'Renamed laptop', 'acquisition_date' => now()->toDateString(),
            'acquisition_cost' => 9999, 'useful_life_years' => 5,
        ]);
        $updateResponse->assertSessionHasErrors('asset');
        $this->assertSame('Office laptop', $asset->fresh()->name);
    }
}
