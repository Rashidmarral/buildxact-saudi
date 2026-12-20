<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Subcontract;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tenant-isolation audit: the subcontract form and the BOQ item form
 * validated project_id / supplier_id / employee_id / unit_id with a bare
 * Rule::exists(table, id). That validator queries the table directly, so
 * Eloquent's company scope never applies, and another company's id was
 * accepted and stored on the new row.
 */
class CrossCompanySubcontractAndBoqValidationTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $name): array
    {
        $company = Company::create(['name' => $name, 'slug' => strtolower($name).'-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_subcontract_cannot_reference_another_companys_project_or_supplier(): void
    {
        [$mine, $owner] = $this->tenant('Mine');
        [$theirs] = $this->tenant('Theirs');

        $myProject = Project::create(['company_id' => $mine->id, 'code' => 'P-1', 'name' => 'Mine', 'status' => 'active']);
        $theirProject = Project::create(['company_id' => $theirs->id, 'code' => 'P-9', 'name' => 'Theirs', 'status' => 'active']);
        $mySupplier = Supplier::create(['company_id' => $mine->id, 'name' => 'My Supplier']);
        $theirSupplier = Supplier::create(['company_id' => $theirs->id, 'name' => 'Their Supplier']);

        $payload = fn (int $projectId, int $supplierId) => [
            'project_id' => $projectId, 'party_type' => 'supplier', 'supplier_id' => $supplierId,
            'contract_value' => 1000, 'retention_percent' => 5, 'status' => 'active',
        ];

        $this->actingAs($owner)->post(route('app.subcontracts.store'), $payload($theirProject->id, $mySupplier->id))
            ->assertSessionHasErrors('project_id');
        $this->actingAs($owner)->post(route('app.subcontracts.store'), $payload($myProject->id, $theirSupplier->id))
            ->assertSessionHasErrors('supplier_id');

        $this->assertSame(0, Subcontract::withoutGlobalScopes()->count());

        $this->actingAs($owner)->post(route('app.subcontracts.store'), $payload($myProject->id, $mySupplier->id))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Subcontract::withoutGlobalScopes()->where('company_id', $mine->id)->count());
    }

    public function test_a_subcontract_cannot_reference_another_companys_employee(): void
    {
        [$mine, $owner] = $this->tenant('Mine');
        [$theirs] = $this->tenant('Theirs');

        $myProject = Project::create(['company_id' => $mine->id, 'code' => 'P-1', 'name' => 'Mine', 'status' => 'active']);
        $theirEmployee = Employee::create(['company_id' => $theirs->id, 'employee_number' => 'E-1', 'full_name' => 'Outsider', 'hire_date' => now(), 'basic_salary' => 100]);

        $this->actingAs($owner)->post(route('app.subcontracts.store'), [
            'project_id' => $myProject->id, 'party_type' => 'employee', 'employee_id' => $theirEmployee->id,
            'contract_value' => 1000, 'retention_percent' => 5, 'status' => 'active',
        ])->assertSessionHasErrors('employee_id');

        $this->assertSame(0, Subcontract::withoutGlobalScopes()->count());
    }

    public function test_a_boq_item_cannot_use_another_companys_unit(): void
    {
        [$mine, $owner] = $this->tenant('Mine');
        [$theirs] = $this->tenant('Theirs');

        $project = Project::create(['company_id' => $mine->id, 'code' => 'P-1', 'name' => 'Mine', 'status' => 'active']);
        $theirUnit = Unit::create(['company_id' => $theirs->id, 'name' => 'Their unit', 'symbol' => 'tu']);
        $myUnit = Unit::create(['company_id' => $mine->id, 'name' => 'My unit', 'symbol' => 'mu']);

        $row = fn (int $unitId) => ['description' => 'Excavation', 'unit_id' => $unitId, 'quantity' => 10, 'rate' => 5];

        $this->actingAs($owner)->post(route('app.projects.boq-items.store', $project), $row($theirUnit->id))
            ->assertSessionHasErrors('unit_id');
        $this->assertSame(0, $project->boqItems()->count());

        $this->actingAs($owner)->post(route('app.projects.boq-items.store', $project), $row($myUnit->id))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $project->boqItems()->count());
    }
}
