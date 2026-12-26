<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_invoice_page_lists_its_own_history_only(): void
    {
        $c = Company::create(['name' => 'H', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $c->id, 'name' => 'Acme']);
        $a = Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-A', 'type' => 'standard', 'status' => 'draft', 'issue_date' => now(), 'due_date' => now(), 'subtotal' => 0, 'vat_amount' => 0, 'total' => 0]);
        $b = Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-B', 'type' => 'standard', 'status' => 'draft', 'issue_date' => now(), 'due_date' => now(), 'subtotal' => 0, 'vat_amount' => 0, 'total' => 0]);
        $this->actingAs($u);
        AuditLog::record('invoice.create', $a, 'Created invoice INV-A');
        AuditLog::record('invoice.create', $b, 'Created invoice INV-B');

        $this->get(route('app.invoices.show', $a))->assertOk()->assertSee('Created invoice INV-A')->assertDontSee('Created invoice INV-B');
    }
}
