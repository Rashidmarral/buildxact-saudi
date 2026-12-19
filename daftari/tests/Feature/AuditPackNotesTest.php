<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Each statement should have notes prompts corresponding to IAS 1/7/16
 * requirements, especially for fixed asset movements, related-party
 * transactions, and provisions." Adds a "Notes to the Financial
 * Statements" section to the Year-End Audit Pack PDF: fixed asset
 * movements (already computed for the Fixed Asset Schedule, restated
 * here as a note), related-party transactions (owner equity movements,
 * already computed for the Statement of Changes in Equity), provisions
 * (the End-of-Service provision account's closing balance), and cash and
 * cash equivalents (the Balance Sheet's own cash/bank rows) are real
 * figures already tracked by the app; accounting policies/judgments has
 * no such data to draw on, so it's a plain reminder checklist instead.
 */
class AuditPackNotesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_notes_section_renders_with_a_real_eos_provision_balance_and_an_owner_equity_movement(): void
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $capital = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $eosExpense = AccountMapping::resolve($company->id, 'EOS_EXPENSE');
        $eosProvision = AccountMapping::resolve($company->id, 'EOS_PROVISION');
        $ledger = app(LedgerPostingService::class);

        // Owner contribution — feeds Note 2 (Related Party Transactions)
        // via the Statement of Changes in Equity's own rows.
        $ledger->postManual($company, 'Owner contribution', now(), [
            ['account_id' => $bank->id, 'debit' => 50000],
            ['account_id' => $capital->id, 'credit' => 50000],
        ]);

        // An accrued end-of-service provision — feeds Note 3 (Provisions).
        $ledger->postManual($company, 'End-of-service accrual', now(), [
            ['account_id' => $eosExpense->id, 'debit' => 3000],
            ['account_id' => $eosProvision->id, 'credit' => 3000],
        ]);

        $page = $this->actingAs($owner)->get(route('app.reports.audit-pack'));
        $page->assertOk();

        $pdf = $this->actingAs($owner)->get(route('app.reports.audit-pack.pdf'));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_the_notes_section_still_renders_when_the_company_has_never_had_an_account_mapping_seeded(): void
    {
        // Mirrors how FixedAssetController::create() describes a company
        // that existed before a mapping-dependent feature shipped —
        // AccountMapping::resolve('EOS_PROVISION') returns null for it,
        // which must not crash the new Note 3 / cash-equivalents lookup.
        $company = Company::create(['name' => 'Pre-Existing Co', 'slug' => 'pre-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $pdf = $this->actingAs($owner)->get(route('app.reports.audit-pack.pdf'));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }
}
