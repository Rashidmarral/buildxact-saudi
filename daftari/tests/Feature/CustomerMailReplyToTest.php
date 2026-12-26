<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Support\MailReplyTo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Replies to a customer-facing email must reach the company, not the
 * platform mailbox the message is sent from.
 */
class CustomerMailReplyToTest extends TestCase
{
    use RefreshDatabase;

    private function setUpInvoice(?string $companyEmail): array
    {
        $company = Company::create(['name' => 'Acme Trading', 'slug' => 'acme-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'email' => $companyEmail]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Customer', 'email' => 'client@example.com']);
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-00001', 'issue_date' => now(), 'status' => 'sent',
            'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'amount_paid' => 0]);

        return [$company, $owner, $invoice];
    }

    public function test_a_valid_company_email_becomes_the_reply_to(): void
    {
        $company = new Company(['name' => 'Acme', 'email' => 'billing@acme.sa']);

        $replyTo = MailReplyTo::for($company);

        $this->assertCount(1, $replyTo);
        $this->assertSame('billing@acme.sa', $replyTo[0]->address);
        $this->assertSame('Acme', $replyTo[0]->name);
    }

    public function test_no_reply_to_without_a_usable_company_email(): void
    {
        $this->assertSame([], MailReplyTo::for(null));
        $this->assertSame([], MailReplyTo::for(new Company(['name' => 'A'])));
        $this->assertSame([], MailReplyTo::for(new Company(['name' => 'A', 'email' => '  '])));
        $this->assertSame([], MailReplyTo::for(new Company(['name' => 'A', 'email' => 'not-an-email'])));

        config(['mail.from.address' => 'Billing@Acme.sa']);
        $this->assertSame([], MailReplyTo::for(new Company(['name' => 'A', 'email' => 'billing@acme.sa'])), 'Same as the sender: replies already arrive there.');
    }

    public function test_an_emailed_invoice_replies_to_the_company(): void
    {
        Mail::fake();
        [, $owner, $invoice] = $this->setUpInvoice('accounts@acme.sa');

        $this->actingAs($owner)->post(route('app.invoices.email', $invoice))->assertSessionDoesntHaveErrors();

        Mail::assertQueued(InvoiceMail::class, fn ($mail) => $mail->hasReplyTo('accounts@acme.sa'));
    }

    public function test_an_emailed_invoice_has_no_reply_to_when_the_company_has_no_email(): void
    {
        Mail::fake();
        [, $owner, $invoice] = $this->setUpInvoice(null);

        $this->actingAs($owner)->post(route('app.invoices.email', $invoice))->assertSessionDoesntHaveErrors();

        Mail::assertQueued(InvoiceMail::class, fn ($mail) => $mail->envelope()->replyTo === []);
    }

    public function test_every_customer_facing_mailable_sets_a_reply_to(): void
    {
        // Internal or platform-owned mail: replies are not meant for the company's customers.
        $internal = [
            'MonthlyFinancialStatementsMail', 'OverdueSummaryMail', 'ScheduledReportMail', 'NewDeviceLoginMail', 'TeamInviteMail',
            'PaymentReceiptMail', 'SubscriptionExpiringMail', 'WelcomeMail',
        ];

        $missing = [];
        foreach (glob(app_path('Mail/*.php')) as $file) {
            $name = basename($file, '.php');
            $source = file_get_contents($file);

            if (in_array($name, $internal, true) || ! preg_match("/from: new Address\(config\('mail\.from\.address'\), [^)]*->name\)/", $source)) {
                continue;
            }

            if (! str_contains($source, 'MailReplyTo::for(')) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'These company-to-customer mailables send no Reply-To: '.implode(', ', $missing));
    }
}
