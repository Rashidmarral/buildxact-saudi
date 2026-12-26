<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Item;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An item can carry a default expense account: a bill line for it is pre-filled with that
 * account when the item is picked, instead of the default Operating Expenses.
 */
class ItemDefaultExpenseAccountTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'item_expense_accounts_enabled' => true]);
        Unit::seedDefaults($company->id);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function expense(Company $company, string $code, string $name, array $extra = []): Account
    {
        return Account::create(array_merge(['company_id' => $company->id, 'code' => $code, 'name' => $name, 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true], $extra));
    }

    private function payload(array $extra = []): array
    {
        return array_merge(['name' => 'Subcontractor fee', 'item_type' => 'service', 'unit_price' => 100, 'vat_rate' => 15], $extra);
    }

    public function test_an_item_can_be_saved_with_a_default_expense_account(): void
    {
        [$company, $owner] = $this->world();
        $account = $this->expense($company, '5120', 'Subcontractor Fee');

        $this->actingAs($owner)->post(route('app.items.store'), $this->payload(['expense_account_id' => $account->id]))->assertSessionDoesntHaveErrors();

        $item = Item::where('name', 'Subcontractor fee')->first();
        $this->assertSame($account->id, $item->expense_account_id);
        $this->assertSame('5120', $item->expenseAccount->code);
    }

    public function test_it_can_be_changed_and_cleared_on_edit(): void
    {
        [$company, $owner] = $this->world();
        $a = $this->expense($company, '5120', 'Subcontractor Fee');
        $b = $this->expense($company, '5130', 'Transportation Charges');
        $item = Item::create(['company_id' => $company->id, 'name' => 'Fee', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 15, 'expense_account_id' => $a->id]);

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->payload(['name' => 'Fee', 'expense_account_id' => $b->id]))->assertSessionDoesntHaveErrors();
        $this->assertSame($b->id, $item->fresh()->expense_account_id);

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->payload(['name' => 'Fee', 'expense_account_id' => '']))->assertSessionDoesntHaveErrors();
        $this->assertNull($item->fresh()->expense_account_id);
    }

    public function test_only_this_companys_active_expense_accounts_are_accepted(): void
    {
        [$company, $owner] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = $this->expense($other, '5120', 'Not mine');
        $asset = Account::create(['company_id' => $company->id, 'code' => '1999', 'name' => 'Some asset', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]);
        $inactive = $this->expense($company, '5199', 'Old', ['is_active' => false]);

        foreach ([$foreign, $asset, $inactive] as $account) {
            $this->actingAs($owner)->post(route('app.items.store'), $this->payload(['expense_account_id' => $account->id]))->assertSessionHasErrors('expense_account_id');
        }
        $this->assertSame(0, Item::where('name', 'Subcontractor fee')->count());
    }

    public function test_a_stocked_item_never_keeps_one(): void
    {
        [$company, $owner] = $this->world();
        $account = $this->expense($company, '5120', 'Subcontractor Fee');

        $this->actingAs($owner)->post(route('app.items.store'), $this->payload([
            'name' => 'Widget', 'item_type' => 'physical', 'track_inventory' => 1, 'expense_account_id' => $account->id,
        ]))->assertSessionDoesntHaveErrors();

        $this->assertNull(Item::where('name', 'Widget')->first()->expense_account_id);
    }

    public function test_the_item_form_offers_the_expense_accounts_and_shows_the_chosen_one(): void
    {
        [$company, $owner] = $this->world();
        $account = $this->expense($company, '5120', 'Subcontractor Fee');
        $item = Item::create(['company_id' => $company->id, 'name' => 'Fee', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 15, 'expense_account_id' => $account->id]);

        $this->actingAs($owner)->get(route('app.items.create'))->assertOk()->assertSee('5120 — Subcontractor Fee');
        $this->actingAs($owner)->get(route('app.items.edit', $item))->assertOk()
            ->assertSee('value="'.$account->id.'" selected', false);
    }

    public function test_the_bill_form_hands_the_account_to_the_item_picker(): void
    {
        [$company, $owner] = $this->world();
        $account = $this->expense($company, '5120', 'Subcontractor Fee');
        $service = Item::create(['company_id' => $company->id, 'name' => 'Subcontractor fee', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 15, 'expense_account_id' => $account->id]);
        $plain = Item::create(['company_id' => $company->id, 'name' => 'Plain service', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 15]);

        // Js::from() ships the catalog as a JSON string with the quotes escaped.
        $html = str_replace('\\u0022', '"', $this->actingAs($owner)->get(route('app.bills.create'))->assertOk()->getContent());

        $this->assertMatchesRegularExpression('/"id":'.$service->id.',"name":"Subcontractor fee".*?"expense_account_id":'.$account->id.'/s', $html);
        $this->assertMatchesRegularExpression('/"id":'.$plain->id.',"name":"Plain service".*?"expense_account_id":null/s', $html);
        $this->assertStringContainsString("tr.dataset.accountAuto", $html, 'the picker fills the line account');
    }

    public function test_a_bill_posts_each_line_to_its_own_item_account(): void
    {
        [$company, $owner] = $this->world();
        $a = $this->expense($company, '5120', 'Subcontractor Fee');
        $b = $this->expense($company, '5130', 'Transportation Charges');
        $supplier = \App\Models\Supplier::create(['company_id' => $company->id, 'name' => 'S']);
        $subcontract = Item::create(['company_id' => $company->id, 'name' => 'Subcontractor fee', 'item_type' => 'service', 'unit_price' => 44500, 'vat_rate' => 15, 'expense_account_id' => $a->id]);
        $transport = Item::create(['company_id' => $company->id, 'name' => 'Transportation', 'item_type' => 'service', 'unit_price' => 66000, 'vat_rate' => 15, 'expense_account_id' => $b->id]);

        // What the form submits once the picker has filled each line's account from its item.
        $this->actingAs($owner)->post(route('app.bills.store'), [
            'supplier_id' => $supplier->id, 'bill_date' => now()->toDateString(),
            'items' => [
                ['item_id' => $subcontract->id, 'description' => 'Subcontractor fee', 'quantity' => 1, 'unit_price' => 44500, 'vat_rate' => 15, 'account_id' => $subcontract->expense_account_id],
                ['item_id' => $transport->id, 'description' => 'Transportation', 'quantity' => 1, 'unit_price' => 66000, 'vat_rate' => 15, 'account_id' => $transport->expense_account_id],
            ],
        ])->assertSessionDoesntHaveErrors();
        $bill = \App\Models\Bill::latest('id')->firstOrFail();
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        $debit = fn (Account $acc) => round((float) \App\Models\JournalEntryLine::where('account_id', $acc->id)->sum('debit'), 2);
        $this->assertSame(44500.00, $debit($a));
        $this->assertSame(66000.00, $debit($b));
    }

    public function test_the_setting_is_off_by_default_and_the_settings_page_offers_it(): void
    {
        [$company, $owner] = $this->world();
        $fresh = Company::create(['name' => 'Fresh', 'slug' => 'fr-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->assertFalse($fresh->fresh()->item_expense_accounts_enabled);

        $this->actingAs($owner)->get(route('app.settings.index'))->assertOk()->assertSee('name="item_expense_accounts_enabled"', false);
    }

    public function test_the_setting_can_be_switched_on_and_off_from_the_settings_page(): void
    {
        [$company, $owner] = $this->world();
        $base = ['name' => $company->name, 'invoice_prefix' => 'INV-', 'primary_customer_type' => 'mixed', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up'];

        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['item_expense_accounts_enabled' => 0])->assertSessionDoesntHaveErrors();
        $this->assertFalse($company->fresh()->item_expense_accounts_enabled);

        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['item_expense_accounts_enabled' => 1])->assertSessionDoesntHaveErrors();
        $this->assertTrue($company->fresh()->item_expense_accounts_enabled);
    }

    public function test_with_the_setting_off_the_item_form_hides_the_field_and_ignores_it(): void
    {
        [$company, $owner] = $this->world();
        $company->update(['item_expense_accounts_enabled' => false]);
        $account = $this->expense($company, '5120', 'Subcontractor Fee');

        $this->actingAs($owner)->get(route('app.items.create'))->assertOk()->assertDontSee('name="expense_account_id"', false);

        $this->actingAs($owner)->post(route('app.items.store'), $this->payload(['expense_account_id' => $account->id]))->assertSessionDoesntHaveErrors();
        $this->assertNull(Item::where('name', 'Subcontractor fee')->first()->expense_account_id, 'a value sent while off is ignored');
    }

    public function test_switching_it_off_keeps_what_is_stored_but_stops_the_pre_fill(): void
    {
        [$company, $owner] = $this->world();
        $account = $this->expense($company, '5120', 'Subcontractor Fee');
        $item = Item::create(['company_id' => $company->id, 'name' => 'Subcontractor fee', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 15, 'expense_account_id' => $account->id]);
        $company->update(['item_expense_accounts_enabled' => false]);

        $this->actingAs($owner)->put(route('app.items.update', $item), $this->payload(['name' => 'Subcontractor fee renamed']))->assertSessionDoesntHaveErrors();
        $this->assertSame($account->id, $item->fresh()->expense_account_id, 'an edit while off does not wipe it');

        $html = str_replace('\\u0022', '"', $this->actingAs($owner)->get(route('app.bills.create'))->assertOk()->getContent());
        $this->assertMatchesRegularExpression('/"id":'.$item->id.',"name":"Subcontractor fee renamed".*?"expense_account_id":null/s', $html);

        $company->update(['item_expense_accounts_enabled' => true]);
        $owner = $owner->fresh(); // the signed-in user carries the company it loaded earlier
        $html = str_replace('\\u0022', '"', $this->actingAs($owner)->get(route('app.bills.create'))->assertOk()->getContent());
        $this->assertMatchesRegularExpression('/"id":'.$item->id.',"name":"Subcontractor fee renamed".*?"expense_account_id":'.$account->id.'/s', $html);
    }
}
