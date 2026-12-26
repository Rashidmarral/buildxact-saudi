<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WhtRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhtCertificateTest extends TestCase
{
    use RefreshDatabase;

    public function test_certificate_is_a_pdf_for_one_supplier_and_404_without_withholding(): void
    {
        $company = Company::create(['name' => 'W Co', 'slug' => 'w-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $sup = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S1', 'name' => 'Foreign Ltd', 'country' => 'GB']);
        $none = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S2', 'name' => 'Local Co']);
        $rate = WhtRate::create(['company_id' => $company->id, 'code' => 'tc', 'name' => 'Consulting', 'rate' => 5, 'is_active' => true]);
        $bill = Bill::forceCreate(['company_id' => $company->id, 'supplier_id' => $sup->id, 'bill_number' => 'B-1', 'status' => 'posted', 'bill_date' => '2027-03-01', 'subtotal' => 1000, 'total' => 1000, 'wht_rate_id' => $rate->id, 'wht_amount' => 50]);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'is_active' => true]);
        $v = PaymentVoucher::forceCreate(['company_id' => $company->id, 'bank_account_id' => $bank->id, 'voucher_number' => 'PV-1', 'payee_name' => 'Foreign Ltd', 'bill_id' => $bill->id, 'date' => '2027-03-05', 'amount' => 950, 'wht_amount' => 50, 'status' => 'posted']);

        $q = ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31'];
        $res = $this->get(route('app.reports.wht-certificate', ['supplier' => $sup->id] + $q));
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('WHTC-'.$sup->id.'-20270301-20270331', $res->headers->get('Content-Disposition'));

        $this->get(route('app.reports.wht-certificate', ['supplier' => $none->id] + $q))->assertNotFound();
        $this->get(route('app.reports.wht-return', $q))->assertOk()->assertSee('Certificate');
    }
}
