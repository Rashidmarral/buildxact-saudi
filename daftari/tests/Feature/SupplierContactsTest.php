<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierContactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_contacts_are_saved_replaced_and_shown_on_the_edit_form(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $base = ['type' => 'company', 'name' => 'Sup Co'];
        $this->actingAs($owner)->post(route('app.suppliers.store'), $base + ['contacts' => [
            ['name' => 'Sales Sara', 'phone' => '0501234567', 'email' => 'sara@example.com'],
            ['name' => '', 'phone' => 'ignored'],
            ['name' => 'Accounts Ali', 'email' => 'ali@example.com'],
        ]])->assertSessionHasNoErrors();

        $supplier = Supplier::where('name', 'Sup Co')->first();
        $this->assertSame(['Sales Sara', 'Accounts Ali'], $supplier->contacts()->orderBy('id')->pluck('name')->all());
        $this->actingAs($owner)->get(route('app.suppliers.edit', $supplier))->assertOk()->assertSee('Sales Sara')->assertSee('ali@example.com');

        $this->actingAs($owner)->put(route('app.suppliers.update', $supplier), $base + ['contacts' => [['name' => 'Only One']]])->assertSessionHasNoErrors();
        $this->assertSame(['Only One'], $supplier->contacts()->pluck('name')->all());
    }
}
