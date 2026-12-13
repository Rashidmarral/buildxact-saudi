<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecycleBinTest extends TestCase
{
    use RefreshDatabase;

    private function setupInvoice(string $status = 'draft'): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-9', 'issue_date' => now(), 'due_date' => now(), 'status' => $status, 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);

        return [$company, $owner, $invoice];
    }

    public function test_deleted_draft_invoice_is_listed_and_can_be_restored(): void
    {
        [, $owner, $invoice] = $this->setupInvoice();
        $invoice->delete();
        $this->assertNull(Invoice::find($invoice->id));

        $this->actingAs($owner)->get(route('app.recycle-bin.index'))->assertOk()->assertSee('INV-9')->assertSee('Restore');
        $this->actingAs($owner)->post(route('app.recycle-bin.restore', ['invoices', $invoice->id]))->assertSessionHas('status');

        $this->assertNotNull(Invoice::find($invoice->id));
    }

    public function test_a_posted_invoice_in_the_bin_cannot_be_restored(): void
    {
        [, $owner, $invoice] = $this->setupInvoice('sent');
        $invoice->delete();

        $this->actingAs($owner)->post(route('app.recycle-bin.restore', ['invoices', $invoice->id]))->assertSessionHasErrors('restore');
        $this->assertNull(Invoice::find($invoice->id));
    }

    public function test_only_owners_see_it_and_other_companies_records_are_invisible(): void
    {
        [$company, $owner, $invoice] = $this->setupInvoice();
        $invoice->delete();
        $member = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        [, $otherOwner] = $this->setupInvoice();

        $this->actingAs($member)->get(route('app.recycle-bin.index'))->assertForbidden();
        $this->actingAs($member)->post(route('app.recycle-bin.restore', ['invoices', $invoice->id]))->assertForbidden();
        $this->actingAs($otherOwner)->get(route('app.recycle-bin.index'))->assertOk()->assertDontSee('INV-9');
        $this->actingAs($otherOwner)->post(route('app.recycle-bin.restore', ['invoices', $invoice->id]))->assertNotFound();
    }
}
