<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartyChangeHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_employee_salary_and_iban_changes_are_recorded_with_masking(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $employee = Employee::create(['company_id' => $owner->company_id, 'employee_number' => 'E1', 'full_name' => 'Sara', 'hire_date' => '2026-01-01', 'basic_salary' => 5000, 'iban' => 'SA0380000000608010167519', 'status' => 'active']);

        $employee->update(['basic_salary' => 6000, 'iban' => 'SA0380000000608010160000']);

        $log = AuditLog::where('action', 'employee.change')->latest('id')->firstOrFail();
        $this->assertSame('5000.00', $log->old_value['Basic salary']);
        $this->assertSame('6000.00', $log->new_value['Basic salary']);
        $this->assertStringNotContainsString('0380000000608010167519', json_encode($log->old_value));
        $this->assertStringEndsWith('7519', $log->old_value['IBAN']);
    }

    public function test_client_and_supplier_credit_changes_are_recorded_and_untracked_edits_are_not(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $client = Client::create(['company_id' => $owner->company_id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Acme', 'credit_limit' => 1000]);
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'supplier_code' => 'S1', 'name' => 'Steel', 'payment_terms_days' => 30]);

        $client->update(['credit_limit' => 2500]);
        $supplier->update(['payment_terms_days' => 60]);
        $client->update(['notes' => 'only a note changed']);

        $this->assertSame(1, AuditLog::where('action', 'client.change')->count());
        $this->assertSame('2500.00', AuditLog::where('action', 'client.change')->firstOrFail()->new_value['Credit limit']);
        $this->assertSame('60', AuditLog::where('action', 'supplier.change')->firstOrFail()->new_value['Payment terms (days)']);
    }
}
