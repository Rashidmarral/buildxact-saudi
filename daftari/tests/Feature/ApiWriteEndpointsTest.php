<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** POST /items and the draft-only POST /invoices on the public API. */
class ApiWriteEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'API W', 'slug' => 'apiw-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function client(User $u, string $code = 'C1'): Client
    {
        return Client::create(['company_id' => $u->company_id, 'client_code' => $code, 'name' => 'Client '.$code]);
    }

    public function test_item_can_be_created_with_a_write_token(): void
    {
        $o = $this->owner();
        Sanctum::actingAs($o, ['read', 'write']);

        $this->postJson('/api/v1/items', [
            'name' => 'Cement bag', 'item_type' => 'physical', 'unit_price' => 20, 'vat_rate' => 15, 'sku' => 'CEM-1', 'track_inventory' => true,
        ])->assertCreated()->assertJsonPath('name', 'Cement bag');

        $item = Item::withoutGlobalScopes()->where('company_id', $o->company_id)->first();
        $this->assertSame('CEM-1', $item->sku);
        $this->assertTrue((bool) $item->track_inventory);

        $this->postJson('/api/v1/items', ['name' => 'Dup', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 15, 'sku' => 'CEM-1'])
            ->assertStatus(422)->assertJsonValidationErrors('sku');
        $this->postJson('/api/v1/items', ['name' => 'Bad', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 150])
            ->assertStatus(422)->assertJsonValidationErrors('vat_rate');
    }

    public function test_read_only_token_cannot_write(): void
    {
        $o = $this->owner();
        $c = $this->client($o);
        Sanctum::actingAs($o, ['read']);

        $this->postJson('/api/v1/items', ['name' => 'X', 'item_type' => 'service', 'unit_price' => 1, 'vat_rate' => 15])->assertForbidden();
        $this->postJson('/api/v1/invoices', ['client_id' => $c->id])->assertForbidden();
    }

    public function test_invoice_is_created_as_a_draft_with_correct_totals_and_nothing_posted(): void
    {
        $o = $this->owner();
        $c = $this->client($o);
        Sanctum::actingAs($o, ['read', 'write']);

        $res = $this->postJson('/api/v1/invoices', [
            'client_id' => $c->id, 'issue_date' => '2027-03-01', 'due_date' => '2027-03-31',
            'items' => [
                ['description' => 'Work', 'quantity' => 2, 'unit_price' => 100, 'vat_rate' => 15],
                ['description' => 'Export part', 'quantity' => 1, 'unit_price' => 50, 'vat_rate' => 0],
            ],
        ])->assertCreated();

        $inv = Invoice::withoutGlobalScopes()->where('company_id', $o->company_id)->firstOrFail();
        $this->assertSame('draft', $inv->status);
        $this->assertNotEmpty($inv->invoice_number);
        $this->assertEquals(250.00, (float) $inv->subtotal);
        $this->assertEquals(30.00, (float) $inv->vat_total);
        $this->assertEquals(280.00, (float) $inv->total);
        $this->assertSame($inv->invoice_number, $res->json('invoice_number'));
        $this->assertSame(0, \App\Models\JournalEntry::withoutGlobalScopes()->where('company_id', $o->company_id)->count());
    }

    public function test_invoice_rejects_another_companys_client_and_item_and_empty_lines(): void
    {
        $o = $this->owner();
        $other = $this->owner();
        $theirClient = $this->client($other, 'X1');
        $theirItem = Item::create(['company_id' => $other->company_id, 'name' => 'Theirs', 'item_type' => 'service', 'unit_price' => 5, 'vat_rate' => 15]);
        $mine = $this->client($o);
        Sanctum::actingAs($o, ['read', 'write']);

        $line = ['description' => 'L', 'quantity' => 1, 'unit_price' => 10];
        $this->postJson('/api/v1/invoices', ['client_id' => $theirClient->id, 'issue_date' => '2027-03-01', 'items' => [$line]])
            ->assertStatus(422)->assertJsonValidationErrors('client_id');
        $this->postJson('/api/v1/invoices', ['client_id' => $mine->id, 'issue_date' => '2027-03-01', 'items' => [$line + ['item_id' => $theirItem->id]]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.item_id');
        $this->postJson('/api/v1/invoices', ['client_id' => $mine->id, 'issue_date' => '2027-03-01', 'items' => []])
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }
}
