<?php

namespace Tests\Feature;

use App\Mail\OverdueSummaryMail;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OverdueSummaryEmailTest extends TestCase
{
    use RefreshDatabase;

    private function inv(Company $c, Client $client, string $no, string $status, string $due, float $total = 115, $disputed = null): Invoice
    {
        return Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => $no, 'type' => 'standard', 'status' => $status, 'issue_date' => now()->subDays(60), 'due_date' => $due, 'subtotal' => $total / 1.15, 'vat_amount' => $total - $total / 1.15, 'total' => $total, 'disputed_at' => $disputed]);
    }

    public function test_one_email_lists_every_overdue_invoice_and_skips_the_rest(): void
    {
        Mail::fake();
        $c = Company::create(['name' => 'S', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $c->id, 'name' => 'Acme', 'email' => 'acme@example.com']);
        $this->inv($c, $client, 'INV-1', 'sent', now()->subDays(40)->toDateString());
        $this->inv($c, $client, 'INV-2', 'sent', now()->subDays(10)->toDateString(), 230);
        $this->inv($c, $client, 'INV-3', 'sent', now()->addDays(5)->toDateString());
        $this->inv($c, $client, 'INV-4', 'sent', now()->subDays(20)->toDateString(), 115, now());
        $this->inv($c, $client, 'INV-5', 'paid', now()->subDays(20)->toDateString());

        $this->actingAs($u)->post(route('app.clients.overdue-summary', $client))->assertSessionHas('status');

        Mail::assertQueued(OverdueSummaryMail::class, function (OverdueSummaryMail $m) {
            return $m->hasTo('acme@example.com')
                && $m->invoices->pluck('invoice_number')->sort()->values()->all() === ['INV-1', 'INV-2']
                && abs($m->total - 345) < 0.01
                && str_contains($m->render(), 'INV-2');
        });
        $this->assertNotNull($client->fresh()->last_contacted_at);
    }

    public function test_a_client_without_email_or_overdue_invoices_gets_nothing(): void
    {
        Mail::fake();
        $c = Company::create(['name' => 'S', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $noMail = Client::create(['company_id' => $c->id, 'name' => 'NoMail']);
        $clean = Client::create(['company_id' => $c->id, 'name' => 'Clean', 'email' => 'c@example.com']);
        $this->inv($c, $clean, 'INV-9', 'sent', now()->addDays(3)->toDateString());

        $this->actingAs($u)->post(route('app.clients.overdue-summary', $noMail))->assertSessionHasErrors('email');
        $this->post(route('app.clients.overdue-summary', $clean))->assertSessionHas('status');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }
}
