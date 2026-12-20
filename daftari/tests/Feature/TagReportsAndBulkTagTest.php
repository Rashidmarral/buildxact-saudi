<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TagReportsAndBulkTagTest extends TestCase
{
    use RefreshDatabase;

    private function company(): array
    {
        $company = Company::create(['name' => 'Tag Co.', 'slug' => 'tag-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function invoice(Company $company, Client $client, float $amount): Invoice
    {
        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(), 'status' => 'sent',
            'issue_date' => now()->startOfYear()->addMonth()->toDateString(), 'due_date' => now()->addMonth()->toDateString(),
            'subtotal' => $amount, 'vat_total' => 0, 'total' => $amount, 'currency' => 'SAR', 'is_imported' => false,
        ]);
    }

    public function test_the_sales_analysis_can_be_limited_to_clients_with_a_tag(): void
    {
        [$company, $owner] = $this->company();
        $vip = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'VIP Client']);
        $other = Client::create(['company_id' => $company->id, 'client_code' => 'C2', 'type' => 'company', 'name' => 'Other Client']);
        Tag::sync($vip, ['VIP']);
        $this->invoice($company, $vip, 1000);
        $this->invoice($company, $other, 400);
        $tag = Tag::where('name', 'VIP')->first();

        $all = $this->actingAs($owner)->get(route('app.reports.sales-analysis'))->viewData('total');
        $tagged = $this->actingAs($owner)->get(route('app.reports.sales-analysis', ['tag' => $tag->id]))->assertOk();

        $this->assertEqualsWithDelta(1400.0, (float) $all, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $tagged->viewData('total'), 0.001);
        $this->assertCount(1, $tagged->viewData('rows'));
    }

    public function test_the_purchase_analysis_can_be_limited_to_suppliers_with_a_tag(): void
    {
        [$company, $owner] = $this->company();
        $tagged = Supplier::create(['company_id' => $company->id, 'name' => 'Steel Co']);
        $other = Supplier::create(['company_id' => $company->id, 'name' => 'Paper Co']);
        Tag::sync($tagged, ['Materials']);
        foreach ([[$tagged, 700], [$other, 200]] as [$s, $amt]) {
            Bill::create(['company_id' => $company->id, 'supplier_id' => $s->id, 'bill_number' => 'B-'.uniqid(), 'bill_date' => now()->startOfYear()->addMonth(), 'status' => 'posted', 'currency' => 'SAR', 'subtotal' => $amt, 'vat_total' => 0, 'total' => $amt]);
        }
        $tag = Tag::where('name', 'Materials')->first();

        $response = $this->actingAs($owner)->get(route('app.reports.purchase-analysis', ['tag' => $tag->id]))->assertOk();
        $this->assertEqualsWithDelta(700.0, (float) $response->viewData('total'), 0.001);
    }

    public function test_another_companys_tag_matches_nothing_instead_of_everything(): void
    {
        [$a, $ownerA] = $this->company();
        [$b, $ownerB] = $this->company();
        $client = Client::create(['company_id' => $b->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'B Client']);
        Tag::sync($client, ['VIP']);
        $this->invoice($b, $client, 500);
        $foreignTag = Tag::withoutGlobalScopes()->where('company_id', $b->id)->first();

        $response = $this->actingAs($ownerA)->get(route('app.reports.sales-analysis', ['tag' => $foreignTag->id]))->assertOk();
        $this->assertEqualsWithDelta(0.0, (float) $response->viewData('total'), 0.001);
    }

    public function test_bulk_edit_adds_a_tag_without_removing_existing_ones(): void
    {
        [$company, $owner] = $this->company();
        $one = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'One']);
        $two = Client::create(['company_id' => $company->id, 'client_code' => 'C2', 'type' => 'company', 'name' => 'Two']);
        Tag::sync($one, ['Old']);
        Tag::sync($two, ['Gov']);

        $this->actingAs($owner)->post(route('app.clients.bulk-edit'), ['ids' => [$one->id, $two->id], 'stage' => 'preview', 'add_tag' => 'Gov'])
            ->assertOk()->assertSee('+ Gov');
        $this->actingAs($owner)->post(route('app.clients.bulk-edit'), ['ids' => [$one->id, $two->id], 'stage' => 'apply', 'add_tag' => 'Gov'])
            ->assertSessionDoesntHaveErrors();

        $this->assertEqualsCanonicalizing(['Old', 'Gov'], Tag::forRecord($one->fresh())->pluck('name')->all());
        $this->assertSame(['Gov'], Tag::forRecord($two->fresh())->pluck('name')->all()); // already had it: unchanged
    }

    public function test_bulk_edit_still_changes_payment_terms_alongside_a_tag(): void
    {
        [$company, $owner] = $this->company();
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'One', 'payment_terms_days' => 10]);

        $this->actingAs($owner)->post(route('app.clients.bulk-edit'), ['ids' => [$client->id], 'stage' => 'apply', 'payment_terms_days' => 45, 'add_tag' => 'Net45'])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(45, (int) $client->fresh()->payment_terms_days);
        $this->assertSame(['Net45'], Tag::forRecord($client->fresh())->pluck('name')->all());
    }
}
