<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class PrivacyToolsTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $name): array
    {
        $c = Company::create(['name' => $name, 'slug' => strtolower($name).'-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);

        return [$c, User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active'])];
    }

    public function test_company_export_contains_own_data_only_and_no_secrets(): void
    {
        [$a, $ownerA] = $this->company('Alpha');
        [$b] = $this->company('Beta');
        Client::create(['company_id' => $a->id, 'name' => 'Alpha Customer', 'email' => 'x@alpha.test']);
        Client::create(['company_id' => $b->id, 'name' => 'Beta Secret Customer']);

        $response = $this->actingAs($ownerA)->post(route('app.settings.privacy.export'))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $clients = $zip->getFromName('clients.csv');
        $this->assertStringContainsString('Alpha Customer', $clients);
        $this->assertStringNotContainsString('Beta Secret Customer', $clients);

        $users = $zip->getFromName('users.csv');
        $this->assertNotFalse($users);
        $header = strtok(ltrim($users, "\xEF\xBB\xBF"), "\n");
        $this->assertStringNotContainsString('password', $header);
        $this->assertStringNotContainsString('remember_token', $header);
        $this->assertStringContainsString('alpha', strtolower($zip->getFromName('companies.csv')));
        $this->assertStringNotContainsString('beta', strtolower($zip->getFromName('companies.csv')));
        $zip->close();
    }

    public function test_only_owners_can_use_the_tools(): void
    {
        [$c] = $this->company('Alpha');
        $member = User::factory()->create(['role' => 'member', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($member)->get(route('app.settings.privacy'))->assertForbidden();
        $this->actingAs($member)->post(route('app.settings.privacy.export'))->assertForbidden();
    }

    public function test_person_export_and_anonymise_a_settled_customer(): void
    {
        [$c, $owner] = $this->company('Alpha');
        $client = Client::create(['company_id' => $c->id, 'name' => 'Sara Almutairi', 'email' => 'sara@x.test', 'phone' => '0500000000', 'notes' => 'VIP']);
        $client->glAccount();
        ClientContact::create(['client_id' => $client->id, 'name' => 'Her PA', 'email' => 'pa@x.test']);
        $paid = Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'issue_date' => now(), 'due_date' => now(), 'status' => 'paid', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'amount_paid' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);

        $this->actingAs($owner)->get(route('app.settings.privacy', ['type' => 'client', 'q' => 'sara']))->assertOk()->assertSee('Sara Almutairi');
        $json = $this->actingAs($owner)->get(route('app.settings.privacy.person-export', ['client', $client->id]))->assertOk()->streamedContent();
        $this->assertStringContainsString('sara@x.test', $json);
        $this->assertStringContainsString('I-1', $json);

        $this->actingAs($owner)->post(route('app.settings.privacy.person-erase', ['client', $client->id]), ['reason' => 'Customer request'])->assertSessionHas('status');
        $client->refresh();
        $this->assertNotNull($client->anonymised_at);
        $this->assertStringStartsWith('Erased', $client->name);
        $this->assertNull($client->email);
        $this->assertNull($client->phone);
        $this->assertSame(0, $client->contacts()->count());
        $this->assertStringStartsWith('Erased', $client->account->name);
        $this->assertSame('I-1', $paid->fresh()->invoice_number);  // the tax record stays
        $this->assertDatabaseHas('audit_logs', ['action' => 'privacy.anonymise']);

        // doing it twice is refused
        $this->actingAs($owner)->post(route('app.settings.privacy.person-erase', ['client', $client->id]), ['reason' => 'again'])->assertSessionHas('error');
    }

    public function test_cannot_anonymise_someone_who_still_owes_or_is_owed(): void
    {
        [$c, $owner] = $this->company('Alpha');
        $client = Client::create(['company_id' => $c->id, 'name' => 'Debtor']);
        Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'I-9', 'issue_date' => now(), 'due_date' => now(), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'amount_paid' => 0, 'discount_type' => 'fixed', 'discount_value' => 0]);
        $this->actingAs($owner)->post(route('app.settings.privacy.person-erase', ['client', $client->id]), ['reason' => 'x'])->assertSessionHas('error');
        $this->assertNull($client->fresh()->anonymised_at);

        $emp = Employee::create(['company_id' => $c->id, 'employee_number' => 'E-1', 'hire_date' => '2024-01-01', 'full_name' => 'Active Emp', 'status' => 'active', 'basic_salary' => 1000, 'national_id' => '1234567890']);
        $this->actingAs($owner)->post(route('app.settings.privacy.person-erase', ['employee', $emp->id]), ['reason' => 'x'])->assertSessionHas('error');
        $emp->update(['status' => 'terminated']);
        $this->actingAs($owner)->post(route('app.settings.privacy.person-erase', ['employee', $emp->id]), ['reason' => 'x'])->assertSessionHas('status');
        $this->assertNull($emp->fresh()->national_id);
    }

    public function test_cannot_reach_another_companys_person(): void
    {
        [$a, $ownerA] = $this->company('Alpha');
        [$b] = $this->company('Beta');
        $theirs = Supplier::create(['company_id' => $b->id, 'name' => 'Theirs']);
        $this->actingAs($ownerA)->get(route('app.settings.privacy.person-export', ['supplier', $theirs->id]))->assertNotFound();
        $this->actingAs($ownerA)->post(route('app.settings.privacy.person-erase', ['supplier', $theirs->id]), ['reason' => 'x'])->assertNotFound();
    }
}
