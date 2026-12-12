<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ClientCreditLimitTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true]);
        $company = Company::create(['name' => 'CL Co.', 'slug' => 'cl-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function invoice(User $owner, Client $client, float $price, bool $send = true)
    {
        return $this->actingAs($owner)->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(),
            'items' => [['description' => 'Work', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0]],
            'send_immediately' => $send ? '1' : '0',
        ]);
    }

    public function test_an_invoice_within_the_limit_is_sent_and_one_over_it_is_blocked_as_draft(): void
    {
        [$company, $owner] = $this->setUpAll();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Limited', 'credit_limit' => 1000]);

        $this->invoice($owner, $client, 600)->assertSessionHasNoErrors();
        $this->assertSame('sent', $client->invoices()->first()->status);
        $this->assertSame(600.0, $client->receivableExposure());

        $this->invoice($owner, $client, 500)->assertSessionHasErrors('invoice');
        $this->assertSame(1, $client->invoices()->where('status', 'sent')->count());
        $this->assertSame(1, $client->invoices()->where('status', 'draft')->count());
    }

    public function test_paying_down_the_balance_frees_up_the_limit(): void
    {
        [$company, $owner] = $this->setUpAll();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Limited', 'credit_limit' => 1000]);
        $this->invoice($owner, $client, 900);
        $first = $client->invoices()->first();
        $first->update(['amount_paid' => 900]);

        $this->assertSame(0.0, $client->fresh()->receivableExposure());
        $this->invoice($owner, $client, 900)->assertSessionHasNoErrors();
    }

    public function test_opening_balance_counts_and_no_limit_means_unlimited(): void
    {
        [$company, $owner] = $this->setUpAll();
        $limited = Client::create(['company_id' => $company->id, 'name' => 'A', 'credit_limit' => 1000, 'initial_balance' => 800]);
        $unlimited = Client::create(['company_id' => $company->id, 'name' => 'B', 'initial_balance' => 800]);

        $this->invoice($owner, $limited, 300)->assertSessionHasErrors('invoice');
        $this->invoice($owner, $unlimited, 300)->assertSessionHasNoErrors();
        $this->assertSame('sent', $unlimited->invoices()->first()->status);
    }

    public function test_an_existing_draft_cannot_be_sent_over_the_limit_and_limit_is_editable(): void
    {
        [$company, $owner] = $this->setUpAll();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Limited', 'credit_limit' => 100]);
        $this->invoice($owner, $client, 500, send: false);
        $draft = $client->invoices()->first();

        $this->post(route('app.invoices.send', $draft))->assertSessionHasErrors('invoice');
        $this->assertSame('draft', $draft->fresh()->status);

        $this->put(route('app.clients.update', $client), [
            'client_code' => $client->client_code, 'type' => 'company', 'name' => 'Limited', 'credit_limit' => 1000,
        ])->assertSessionHasNoErrors();
        $this->assertSame('1000.00', (string) $client->fresh()->credit_limit);
        $this->post(route('app.invoices.send', $draft))->assertSessionHasNoErrors();
    }
}
