<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseSplitTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $c = Company::create(['name' => 'X', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        TaxRate::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);
        $a1 = Account::create(['company_id' => $c->id, 'code' => '5810', 'name' => 'Supplies', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        $a2 = Account::create(['company_id' => $c->id, 'code' => '5820', 'name' => 'Hospitality', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        $cat1 = ExpenseCategory::create(['company_id' => $c->id, 'name' => 'Supplies', 'linked_account_id' => $a1->id]);
        $cat2 = ExpenseCategory::create(['company_id' => $c->id, 'name' => 'Hospitality', 'linked_account_id' => $a2->id]);
        $bank = BankAccount::create(['company_id' => $c->id, 'name' => 'Main', 'type' => 'bank', 'is_active' => true]);

        return [$c, $a1, $a2, $cat1, $cat2, $bank];
    }

    private function body(array $over = []): array
    {
        return $over + ['gross_amount' => 230, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'description' => 'Supermarket'];
    }

    public function test_a_receipt_can_be_split_and_each_category_account_is_debited_its_share(): void
    {
        [$c, $a1, $a2, $cat1, $cat2, $bank] = $this->setUpAll();

        $this->post(route('app.expenses.store'), $this->body([
            'bank_account_id' => $bank->id,
            'splits' => [
                ['expense_category_id' => $cat1->id, 'gross_amount' => 115],
                ['expense_category_id' => $cat2->id, 'gross_amount' => 115],
            ],
        ]))->assertSessionDoesntHaveErrors();

        $expense = Expense::firstOrFail();
        $this->assertCount(2, $expense->splits);
        $this->assertEqualsWithDelta(200, (float) $expense->amount, 0.001);

        $entry = JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->with('lines')->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $entry->lines->firstWhere('account_id', $a1->id)->debit, 0.005);
        $this->assertEqualsWithDelta(100, (float) $entry->lines->firstWhere('account_id', $a2->id)->debit, 0.005);
        $this->assertEqualsWithDelta($entry->lines->sum('debit'), $entry->lines->sum('credit'), 0.005);
    }

    public function test_split_amounts_must_add_up_and_a_plain_expense_is_unchanged(): void
    {
        [$c, , , $cat1, $cat2] = $this->setUpAll();

        $this->post(route('app.expenses.store'), $this->body(['splits' => [
            ['expense_category_id' => $cat1->id, 'gross_amount' => 100],
            ['expense_category_id' => $cat2->id, 'gross_amount' => 100],
        ]]))->assertSessionHasErrors('splits');
        $this->assertSame(0, Expense::count());

        $this->post(route('app.expenses.store'), $this->body(['expense_category_id' => $cat1->id]))->assertSessionDoesntHaveErrors();
        $this->assertSame(0, Expense::firstOrFail()->splits()->count());
    }

    public function test_editing_can_change_or_remove_the_split_and_reposts(): void
    {
        [$c, $a1, $a2, $cat1, $cat2] = $this->setUpAll();
        $this->post(route('app.expenses.store'), $this->body(['splits' => [
            ['expense_category_id' => $cat1->id, 'gross_amount' => 115],
            ['expense_category_id' => $cat2->id, 'gross_amount' => 115],
        ]]));
        $expense = Expense::firstOrFail();

        $this->put(route('app.expenses.update', $expense), $this->body(['expense_category_id' => $cat2->id]))->assertSessionDoesntHaveErrors();

        $this->assertSame(0, $expense->splits()->count());
        $entry = JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->with('lines')->firstOrFail();
        $this->assertEqualsWithDelta(200, (float) $entry->lines->firstWhere('account_id', $a2->id)->debit, 0.005);
        $this->assertNull($entry->lines->firstWhere('account_id', $a1->id));
    }

    public function test_the_form_renders_with_the_split_option(): void
    {
        $this->setUpAll();
        $this->get(route('app.expenses.create'))->assertOk()->assertSee('Split this receipt across several categories');
    }
}
