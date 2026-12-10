<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankRule;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class BankRuleTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'BR Co.', 'slug' => 'br-'.uniqid(), 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0]);
        $recon = BankReconciliation::create(['company_id' => $company->id, 'bank_account_id' => $bank->id, 'statement_date' => '2026-03-31', 'statement_ending_balance' => 0, 'status' => 'in_progress']);
        $fees = Account::create(['company_id' => $company->id, 'code' => '6999', 'name' => 'Bank Fees', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);

        return [$company, $owner, $bank, $recon, $fees];
    }

    private function line(BankReconciliation $r, string $desc, float $amount): BankStatementLine
    {
        return $r->lines()->create(['company_id' => $r->company_id, 'date' => '2026-03-10', 'description' => $desc, 'amount' => $amount]);
    }

    public function test_rule_posts_and_matches_an_outgoing_line_and_skips_non_matching_ones(): void
    {
        [$company, $owner, $bank, $recon, $fees] = $this->setUpAll();
        BankRule::create(['company_id' => $company->id, 'name' => 'Fees', 'contains' => 'service fee', 'direction' => 'out', 'account_id' => $fees->id]);
        $fee = $this->line($recon, 'MONTHLY SERVICE FEE MAR', -25.50);
        $other = $this->line($recon, 'Transfer from client', 900);
        $wrongWay = $this->line($recon, 'SERVICE FEE REFUND', 5);

        $this->post(route('app.bank-reconciliations.apply-rules', $recon))->assertSessionHasNoErrors();

        $entry = JournalEntry::where('source_type', 'manual')->firstOrFail();
        $this->assertSame(25.5, $entry->totalDebit());
        $this->assertSame($fees->id, $entry->lines->firstWhere('debit', '>', 0)->account_id);
        $this->assertSame($bank->fresh()->glAccount()->id, $entry->lines->firstWhere('credit', '>', 0)->account_id);
        $this->assertSame('journal_entry_line', $fee->fresh()->matched_type);
        $this->assertNull($other->fresh()->matched_type);
        $this->assertNull($wrongWay->fresh()->matched_type);
        $this->assertSame(1, BankRule::first()->applied_count);

        // Running again does nothing — the line is matched now.
        $this->post(route('app.bank-reconciliations.apply-rules', $recon));
        $this->assertSame(1, JournalEntry::where('source_type', 'manual')->count());
    }

    public function test_incoming_line_debits_the_bank(): void
    {
        [$company, , $bank, $recon, $fees] = $this->setUpAll();
        BankRule::create(['company_id' => $company->id, 'name' => 'Interest', 'contains' => 'interest', 'direction' => 'in', 'account_id' => $fees->id]);
        $this->line($recon, 'Interest credit', 12);
        $this->post(route('app.bank-reconciliations.apply-rules', $recon));

        $entry = JournalEntry::where('source_type', 'manual')->firstOrFail();
        $this->assertSame($bank->fresh()->glAccount()->id, $entry->lines->firstWhere('debit', '>', 0)->account_id);
    }

    public function test_auto_apply_rule_runs_on_import_and_manual_rule_does_not(): void
    {
        [$company, , , $recon, $fees] = $this->setUpAll();
        BankRule::create(['company_id' => $company->id, 'name' => 'Auto', 'contains' => 'auto fee', 'account_id' => $fees->id, 'auto_apply' => true]);
        BankRule::create(['company_id' => $company->id, 'name' => 'Manual', 'contains' => 'manual fee', 'account_id' => $fees->id, 'auto_apply' => false]);

        $csv = "date,description,amount\n2026-03-05,AUTO FEE X,-10\n2026-03-06,MANUAL FEE Y,-20\n";
        $this->post(route('app.bank-reconciliations.import', $recon), ['file' => UploadedFile::fake()->createWithContent('s.csv', $csv)]);

        $this->assertSame(1, JournalEntry::where('source_type', 'manual')->count());
        $this->assertSame(1, $recon->lines()->whereNull('matched_type')->count());
    }

    public function test_locked_period_reports_failure_and_leaves_the_line_unmatched(): void
    {
        [$company, , , $recon, $fees] = $this->setUpAll();
        BankRule::create(['company_id' => $company->id, 'name' => 'Fees', 'contains' => 'fee', 'account_id' => $fees->id]);
        $company->update(['accounting_lock_date' => '2026-03-31']);
        $line = $this->line($recon, 'FEE', -5);

        $this->post(route('app.bank-reconciliations.apply-rules', $recon))->assertSessionHasErrors('rules');
        $this->assertNull($line->fresh()->matched_type);
    }

    public function test_rule_crud_and_page_render(): void
    {
        [$company, , , , $fees] = $this->setUpAll();
        $this->post(route('app.bank-rules.store'), ['name' => 'X', 'contains' => 'abc', 'direction' => 'any', 'account_id' => $fees->id])->assertSessionHasNoErrors();
        $rule = BankRule::firstOrFail();
        $this->get(route('app.bank-rules.index'))->assertOk()->assertSee('abc');
        $this->post(route('app.bank-rules.toggle', $rule));
        $this->assertFalse($rule->fresh()->is_active);
        $this->delete(route('app.bank-rules.destroy', $rule));
        $this->assertSame(0, BankRule::count());
    }

    public function test_a_statement_line_can_be_split_across_accounts(): void
    {
        [$company, , $bank, $recon, $fees] = $this->setUpAll();
        $vat = Account::create(['company_id' => $company->id, 'code' => '6998', 'name' => 'Fee VAT', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        $line = $this->line($recon, 'CHARGES', -115);

        $this->get(route('app.bank-statement-lines.split', $line))->assertOk();
        $this->post(route('app.bank-statement-lines.split.store', $line), ['splits' => [
            ['account_id' => $fees->id, 'amount' => 100], ['account_id' => $vat->id, 'amount' => 15],
        ]])->assertSessionHasNoErrors();

        $entry = JournalEntry::where('source_type', 'manual')->firstOrFail();
        $this->assertSame(115.0, $entry->totalDebit());
        $this->assertSame(115.0, $entry->totalCredit());
        $this->assertCount(3, $entry->lines);
        $this->assertSame('journal_entry_line', $line->fresh()->matched_type);
        $this->assertSame($bank->fresh()->glAccount()->id, $entry->lines->firstWhere('credit', '>', 0)->account_id);
    }

    public function test_split_must_total_the_line_amount(): void
    {
        [, , , $recon, $fees] = $this->setUpAll();
        $line = $this->line($recon, 'CHARGES', -115);

        $this->post(route('app.bank-statement-lines.split.store', $line), ['splits' => [
            ['account_id' => $fees->id, 'amount' => 100], ['account_id' => $fees->id, 'amount' => 10],
        ]])->assertSessionHasErrors('splits');
        $this->assertSame(0, JournalEntry::where('source_type', 'manual')->count());
        $this->assertNull($line->fresh()->matched_type);
    }
}
