<?php

namespace Tests\Feature;

use App\Mail\StatementMail;
use App\Models\Client;
use App\Models\Company;
use App\Models\EmailLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_sent_email_is_logged_for_its_company_and_listed_only_for_that_company(): void
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        $a = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $b = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $client = Client::create(['company_id' => $a->id, 'name' => 'Cl', 'email' => 'cl@example.com']);

        Mail::to('cl@example.com')->send(new StatementMail($client, $a, 120.0, 'PDFDATA', 'SAR'));

        $this->assertSame(1, EmailLog::withoutGlobalScopes()->where('company_id', $a->id)->count());
        $log = EmailLog::withoutGlobalScopes()->first();
        $this->assertSame('cl@example.com', $log->to_address);
        $this->assertTrue($log->has_attachment);
        $this->assertStringContainsString('Statement', (string) $log->subject);

        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $a->id, 'status' => 'active']);
        $other = User::factory()->create(['role' => 'owner', 'company_id' => $b->id, 'status' => 'active']);

        $this->actingAs($owner)->get(route('app.settings.email-history'))->assertOk()->assertSee('cl@example.com');
        $this->actingAs($owner)->get(route('app.settings.email-history', ['q' => 'nomatch']))->assertOk()->assertDontSee('cl@example.com');
        $this->actingAs($other)->get(route('app.settings.email-history'))->assertOk()->assertDontSee('cl@example.com');
    }

    public function test_old_logs_are_prunable_and_recent_ones_are_not(): void
    {
        $c = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        EmailLog::create(['company_id' => $c->id, 'to_address' => 'old@example.com', 'sent_at' => now()->subDays(200)]);
        EmailLog::create(['company_id' => $c->id, 'to_address' => 'new@example.com', 'sent_at' => now()->subDays(5)]);

        $this->artisan('model:prune', ['--model' => [EmailLog::class]])->assertSuccessful();

        $this->assertSame(['new@example.com'], EmailLog::withoutGlobalScopes()->pluck('to_address')->all());
    }
}
