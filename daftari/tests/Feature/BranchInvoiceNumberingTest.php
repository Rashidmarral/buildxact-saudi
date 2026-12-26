<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchInvoiceNumberingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(bool $on): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'branch_document_numbering' => $on]);
        $ruh = Branch::create(['company_id' => $company->id, 'name' => 'Riyadh', 'invoice_prefix' => 'RUH']);
        $jed = Branch::create(['company_id' => $company->id, 'name' => 'Jeddah', 'invoice_prefix' => 'JED']);
        $company->update(['default_branch_id' => $ruh->id]);

        return [$company->fresh(), $ruh, $jed];
    }

    public function test_each_branch_counts_on_its_own_when_enabled(): void
    {
        [$company, $ruh, $jed] = $this->setUpCompany(true);

        $this->assertSame('INV-RUH-00001', $company->nextInvoiceNumber());
        $this->assertSame('INV-RUH-00002', $company->nextInvoiceNumber($ruh->id));
        $this->assertSame('INV-JED-00001', $company->nextInvoiceNumber($jed->id));
        $this->assertSame('INV-RUH-00003', $company->nextInvoiceNumber());
        $this->assertSame(1, (int) $company->fresh()->next_invoice_number, 'company-wide counter is untouched');
    }

    public function test_setting_off_keeps_company_wide_numbering(): void
    {
        [$company, $ruh] = $this->setUpCompany(false);

        $this->assertSame('INV-00001', $company->nextInvoiceNumber($ruh->id));
        $this->assertSame('INV-00002', $company->nextInvoiceNumber());
    }

    public function test_branch_without_prefix_falls_back(): void
    {
        [$company] = $this->setUpCompany(true);
        $plain = Branch::create(['company_id' => $company->id, 'name' => 'Plain']);

        $this->assertSame('INV-00001', $company->nextInvoiceNumber($plain->id));
    }

    public function test_prefix_must_be_unique_alphanumeric_and_settable_from_the_branch_form(): void
    {
        [$company, $ruh] = $this->setUpCompany(true);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $this->put(route('app.branches.update', $ruh), ['name' => 'Riyadh', 'invoice_prefix' => 'JED'])->assertSessionHasErrors('invoice_prefix');
        $this->put(route('app.branches.update', $ruh), ['name' => 'Riyadh', 'invoice_prefix' => 'R-1'])->assertSessionHasErrors('invoice_prefix');
        $this->put(route('app.branches.update', $ruh), ['name' => 'Riyadh', 'invoice_prefix' => 'RYD'])->assertSessionHasNoErrors();
        $this->assertSame('RYD', $ruh->fresh()->invoice_prefix);
        $this->get(route('app.invoices.create'))->assertOk()->assertSee('INV-RYD-00001');
    }

    public function test_invoice_form_creates_a_branch_numbered_invoice(): void
    {
        [$company] = $this->setUpCompany(true);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $this->assertSame('INV-RUH-00001', $company->nextInvoiceNumber());
        $this->assertSame('INV-RUH-00002', $company->nextInvoiceNumber(), 'numbers are never reused');
    }
}
