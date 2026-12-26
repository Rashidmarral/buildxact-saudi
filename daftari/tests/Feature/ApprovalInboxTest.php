<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\ExpenseClaim;
use App\Models\Invoice;
use App\Models\PendingManualJournalEntry;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_lists_pending_items_across_modules_for_approvers_only(): void
    {
        $company = Company::create(['name' => 'A Co', 'slug' => 'a-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $other = User::factory()->create(['role' => 'staff', 'company_id' => $company->id, 'status' => 'active']);

        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Big Client']);
        $sup = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S1', 'name' => 'Big Supplier']);

        Invoice::forceCreate(['company_id' => $company->id, 'client_id' => $client->id, 'created_by' => $other->id, 'invoice_number' => 'INV-P1', 'status' => 'pending_approval', 'issue_date' => '2027-03-01', 'currency' => 'SAR', 'total' => 500]);
        Invoice::forceCreate(['company_id' => $company->id, 'client_id' => $client->id, 'created_by' => $other->id, 'invoice_number' => 'INV-OK', 'status' => 'sent', 'issue_date' => '2027-03-01', 'currency' => 'SAR', 'total' => 900]);
        Bill::forceCreate(['company_id' => $company->id, 'supplier_id' => $sup->id, 'created_by' => $owner->id, 'bill_number' => 'B-P1', 'status' => 'pending_approval', 'bill_date' => '2027-03-02', 'total' => 250]);
        PendingManualJournalEntry::create(['company_id' => $company->id, 'entry_date' => '2027-03-03', 'description' => 'Accrual', 'lines' => [], 'total' => 1000, 'status' => 'pending_approval', 'created_by' => $other->id]);
        ExpenseClaim::forceCreate(['company_id' => $company->id, 'submitted_by' => $other->id, 'claim_number' => 'EC-1', 'title' => 'Trip', 'status' => 'submitted', 'total' => 80]);

        $res = $this->actingAs($owner)->get(route('app.approvals.inbox'))->assertOk();
        $res->assertSee('INV-P1')->assertSee('B-P1')->assertSee('Accrual')->assertSee('EC-1')->assertDontSee('INV-OK')->assertSee('Submitted by you');
        $this->assertSame(1830.0, $res->viewData('total'));
        $this->assertCount(4, $res->viewData('items'));

        // A user without the approvals permission cannot open it.
        $this->actingAs($other)->get(route('app.approvals.inbox'))->assertForbidden();
    }
}
