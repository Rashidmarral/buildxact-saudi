<?php

namespace Tests\Feature;

use App\Mail\QuotationExpiryReminderMail;
use App\Models\Client;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class QuotationExpiryReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function quote(Company $c, User $u, Client $cl, string $number, string $expiry, string $status = 'issued'): Quotation
    {
        return Quotation::forceCreate(['company_id' => $c->id, 'client_id' => $cl->id, 'created_by' => $u->id, 'quotation_number' => $number, 'type' => 'quotation', 'status' => $status, 'issue_date' => '2027-03-01', 'expiry_date' => $expiry, 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR']);
    }

    public function test_off_by_default_nothing_is_sent(): void
    {
        Carbon::setTestNow('2027-03-10');
        Notification::fake();
        Mail::fake();
        $c = Company::create(['name' => 'Q Co', 'slug' => 'q-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $cl = Client::create(['company_id' => $c->id, 'client_code' => 'C1', 'name' => 'Cl', 'email' => 'cl@example.com']);
        $this->quote($c, $u, $cl, 'Q-1', '2027-03-12');

        $this->artisan('quotations:send-expiry-reminders')->assertSuccessful();

        Notification::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_reminds_creator_once_inside_the_window_and_optionally_the_client(): void
    {
        Carbon::setTestNow('2027-03-10');
        Notification::fake();
        Mail::fake();
        $c = Company::create(['name' => 'Q Co', 'slug' => 'q-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $c->forceFill(['quotation_expiry_reminder_enabled' => true, 'quotation_expiry_reminder_days' => 3, 'quotation_expiry_reminder_email_client' => true])->save();
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $cl = Client::create(['company_id' => $c->id, 'client_code' => 'C1', 'name' => 'Cl', 'email' => 'cl@example.com']);
        $noMail = Client::create(['company_id' => $c->id, 'client_code' => 'C2', 'name' => 'No Mail']);

        $due = $this->quote($c, $u, $cl, 'Q-DUE', '2027-03-12');          // inside window
        $today = $this->quote($c, $u, $cl, 'Q-TODAY', '2027-03-10');      // expires today: still reminded
        $far = $this->quote($c, $u, $cl, 'Q-FAR', '2027-03-20');          // outside window
        $past = $this->quote($c, $u, $cl, 'Q-PAST', '2027-03-05');        // already lapsed
        $draft = $this->quote($c, $u, $cl, 'Q-DRAFT', '2027-03-12', 'draft');
        $accepted = $this->quote($c, $u, $cl, 'Q-ACC', '2027-03-12', 'accepted');
        $silent = $this->quote($c, $u, $noMail, 'Q-NOMAIL', '2027-03-11'); // creator only

        $this->artisan('quotations:send-expiry-reminders')->assertSuccessful();

        Notification::assertSentToTimes($u, GenericNotification::class, 3);
        Mail::assertQueued(QuotationExpiryReminderMail::class, 2);
        Mail::assertQueued(QuotationExpiryReminderMail::class, fn ($m) => $m->hasTo('cl@example.com'));

        foreach ([$due, $today, $silent] as $q) {
            $this->assertNotNull($q->fresh()->expiry_reminded_at);
        }
        foreach ([$far, $past, $draft, $accepted] as $q) {
            $this->assertNull($q->fresh()->expiry_reminded_at);
        }

        // A second run the same day does nothing more.
        $this->artisan('quotations:send-expiry-reminders')->assertSuccessful();
        Notification::assertSentToTimes($u, GenericNotification::class, 3);
        Mail::assertQueued(QuotationExpiryReminderMail::class, 2);

        $html = (new QuotationExpiryReminderMail($due->fresh()))->render();
        $this->assertStringContainsString('Q-DUE', $html);
    }

    public function test_client_email_is_skipped_when_that_option_is_off(): void
    {
        Carbon::setTestNow('2027-03-10');
        Notification::fake();
        Mail::fake();
        $c = Company::create(['name' => 'Q Co', 'slug' => 'q-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $c->forceFill(['quotation_expiry_reminder_enabled' => true])->save();
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $cl = Client::create(['company_id' => $c->id, 'client_code' => 'C1', 'name' => 'Cl', 'email' => 'cl@example.com']);
        $this->quote($c, $u, $cl, 'Q-1', '2027-03-12');

        $this->artisan('quotations:send-expiry-reminders')->assertSuccessful();

        Notification::assertSentToTimes($u, GenericNotification::class, 1);
        Mail::assertNothingQueued();
    }
}
