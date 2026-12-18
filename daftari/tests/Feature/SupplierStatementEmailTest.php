<?php

namespace Tests\Feature;

use App\Mail\SupplierStatementMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SupplierStatementEmailTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(?string $email = 'ap@supplier.test'): array
    {
        $company = Company::create(['name' => 'Stmt Co.', 'slug' => 'st-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup', 'supplier_code' => 'S1', 'is_resident' => true, 'email' => $email]);
        $this->actingAs($owner);

        return [$company, $supplier];
    }

    private function send(Supplier $supplier, array $extra = [])
    {
        return $this->post(route('app.reports.account-statement.email-supplier'), $extra + [
            'supplier_id' => $supplier->id, 'period' => 'this_year',
        ]);
    }

    public function test_the_statement_is_emailed_to_the_supplier_with_a_pdf(): void
    {
        Mail::fake();
        [, $supplier] = $this->setUpAll();

        $this->send($supplier)->assertSessionDoesntHaveErrors()->assertSessionHas('status');

        Mail::assertQueued(SupplierStatementMail::class, fn ($m) => $m->hasTo('ap@supplier.test') && count($m->attachments()) === 1);
    }

    public function test_a_supplier_without_an_email_is_refused(): void
    {
        Mail::fake();
        [, $supplier] = $this->setUpAll(null);

        $this->send($supplier)->assertSessionHasErrors('statement');
        Mail::assertNothingQueued();
    }

    public function test_another_companys_supplier_cannot_be_emailed(): void
    {
        Mail::fake();
        [, $supplier] = $this->setUpAll();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $stranger = User::factory()->create(['role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);

        $this->actingAs($stranger)->post(route('app.reports.account-statement.email-supplier'), ['supplier_id' => $supplier->id])->assertNotFound();
        Mail::assertNothingQueued();
    }

    public function test_the_mail_renders_with_the_balance_wording(): void
    {
        [$company, $supplier] = $this->setUpAll();

        $owe = (new SupplierStatementMail($supplier, $company, 250.0, 'pdf'))->render();
        $this->assertStringContainsString('We owe you', $owe);
        $this->assertStringContainsString('250.00', $owe);

        $credit = (new SupplierStatementMail($supplier, $company, -40.0, 'pdf'))->render();
        $this->assertStringContainsString('You owe us', $credit);
    }

    public function test_the_button_only_shows_for_a_supplier_statement(): void
    {
        [, $supplier] = $this->setUpAll();

        $this->get(route('app.reports.account-statement', ['type' => 'supplier', 'supplier_id' => $supplier->id]))->assertOk()->assertSee('Email to supplier');
        $this->get(route('app.reports.account-statement', ['type' => 'customer']))->assertOk()->assertDontSee('Email to supplier');
    }
}
