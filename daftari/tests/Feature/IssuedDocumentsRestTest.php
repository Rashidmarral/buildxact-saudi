<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Companion to IssuedDocumentsOnlyTest: the statements, customer portal, public
 * link and project totals must also ignore invoices still awaiting approval.
 */
class IssuedDocumentsRestTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Rest Co', 'slug' => 'rest-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->client = Client::create(['company_id' => $this->company->id, 'name' => 'Rest Client']);
    }

    private function invoice(string $status, float $total = 115, array $extra = []): Invoice
    {
        return Invoice::forceCreate($extra + [
            'company_id' => $this->company->id, 'client_id' => $this->client->id, 'invoice_number' => 'INV-'.strtoupper($status).'-'.uniqid(),
            'type' => 'standard', 'status' => $status, 'issue_date' => now()->toDateString(), 'currency' => 'SAR',
            'subtotal' => $total / 1.15, 'vat_total' => $total - $total / 1.15, 'total' => $total, 'public_token' => bin2hex(random_bytes(8)),
        ]);
    }

    public function test_the_customer_portal_dashboard_and_statement_ignore_pending_approval_invoices(): void
    {
        $sent = $this->invoice('sent', 115);
        $pending = $this->invoice('pending_approval', 575);
        $this->invoice('draft', 230);
        $this->invoice('cancelled', 345);

        $dash = $this->withSession(['portal_client_id' => $this->client->id])->get(route('portal.dashboard'));
        $dash->assertOk();
        $this->assertEquals(115.0, (float) $dash->viewData('totalInvoiced'));
        $this->assertEquals(115.0, (float) $dash->viewData('outstanding'));
        $this->assertFalse($dash->viewData('recentInvoices')->contains('id', $pending->id));

        $list = $this->withSession(['portal_client_id' => $this->client->id])->get(route('portal.invoices'));
        $list->assertOk();
        $list->assertSee($sent->invoice_number);
        $list->assertDontSee($pending->invoice_number);

        $statement = $this->withSession(['portal_client_id' => $this->client->id])->get(route('portal.statement'));
        $statement->assertOk();
        $statement->assertSee($sent->invoice_number);
        $statement->assertDontSee($pending->invoice_number);
    }

    public function test_the_public_invoice_link_is_not_available_while_awaiting_approval(): void
    {
        $pending = $this->invoice('pending_approval');
        $sent = $this->invoice('sent');

        $this->get(route('public.invoices.show', [$pending->id, $pending->public_token]))->assertNotFound();
        $this->get(route('public.invoices.show', [$sent->id, $sent->public_token]))->assertOk();
    }

    public function test_the_internal_client_statement_ignores_pending_approval_invoices(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $sent = $this->invoice('sent', 115);
        $pending = $this->invoice('pending_approval', 575);

        $response = $this->actingAs($owner)->get(route('app.client-statements.show', $this->client));
        $response->assertOk();
        $response->assertSee($sent->invoice_number);
        $response->assertDontSee($pending->invoice_number);
    }

    public function test_project_revenue_counts_only_issued_invoices(): void
    {
        $project = Project::forceCreate(['company_id' => $this->company->id, 'name' => 'P1', 'code' => 'P-1', 'status' => 'active']);
        $this->invoice('sent', 115, ['project_id' => $project->id, 'retention_amount' => 5]);
        $this->invoice('pending_approval', 575, ['project_id' => $project->id, 'retention_amount' => 25]);
        $this->invoice('draft', 230, ['project_id' => $project->id]);

        $this->assertEquals(115.0, $project->revenue());
        $this->assertEquals(5.0, $project->retentionHeldTotal());
    }
}
