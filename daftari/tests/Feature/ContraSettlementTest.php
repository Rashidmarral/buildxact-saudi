<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\ContraSettlement;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContraSettlementTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $company = Company::create(['name' => 'Contra Co', 'slug' => 'cc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Both Ltd']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Both Ltd']);

        $inv = fn (string $no, float $total, string $due) => Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $no, 'type' => 'standard', 'status' => 'sent',
            'issue_date' => '2026-01-01', 'due_date' => $due, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => 0,
            'currency' => 'SAR', 'retention_rate' => 0, 'discount_type' => 'fixed', 'discount_value' => 0,
        ]);
        $bill = function (string $no, float $total, string $due) use ($company, $supplier) {
            $b = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $no, 'status' => 'posted', 'bill_date' => '2026-01-01', 'due_date' => $due, 'currency' => 'SAR', 'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => 0]);
            BillItem::create(['bill_id' => $b->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => $total, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $total]);

            return $b;
        };

        return [$company, $owner, $client, $supplier, [$inv('INV-1', 600, '2026-02-01'), $inv('INV-2', 400, '2026-03-01')], [$bill('B-1', 300, '2026-02-01'), $bill('B-2', 500, '2026-03-01')]];
    }

    public function test_offset_settles_oldest_documents_on_both_sides_and_posts_one_entry(): void
    {
        [$company, $owner, $client, $supplier, [$i1, $i2], [$b1, $b2]] = $this->world();

        $this->actingAs($owner)->post(route('app.contra-settlements.store'), [
            'client_id' => $client->id, 'supplier_id' => $supplier->id, 'amount' => 700, 'date' => '2026-04-01',
        ])->assertRedirect();

        $s = ContraSettlement::firstOrFail();
        $this->assertEquals(700, $s->amount);

        // Customer side: 600 clears INV-1, 100 goes against INV-2.
        $this->assertSame('paid', $i1->fresh()->status);
        $this->assertEquals(600, $i1->fresh()->amount_paid);
        $this->assertSame('partially_paid', $i2->fresh()->status);
        $this->assertEquals(100, $i2->fresh()->amount_paid);
        // Supplier side: 300 clears B-1, 400 goes against B-2.
        $this->assertEquals(300, $b1->fresh()->amount_paid);
        $this->assertEquals(400, $b2->fresh()->amount_paid);

        $entry = JournalEntry::where('source_type', 'contra_settlement')->where('source_id', $s->id)->with('lines')->firstOrFail();
        $this->assertCount(2, $entry->lines);
        $this->assertEqualsWithDelta(700, (float) $entry->lines->sum('debit'), 0.005);
        $this->assertEqualsWithDelta(700, (float) $entry->lines->sum('credit'), 0.005);
    }

    public function test_the_amount_is_capped_by_the_smaller_side(): void
    {
        [, $owner, $client, $supplier] = $this->world();   // receivable 1000, payable 800

        $this->actingAs($owner)->post(route('app.contra-settlements.store'), [
            'client_id' => $client->id, 'supplier_id' => $supplier->id, 'amount' => 900, 'date' => '2026-04-01',
        ])->assertSessionHasErrors('amount');

        $this->assertSame(0, ContraSettlement::count());
    }

    public function test_voiding_restores_both_sides_and_reverses_the_entry(): void
    {
        [, $owner, $client, $supplier, [$i1, $i2], [$b1, $b2]] = $this->world();
        $this->actingAs($owner)->post(route('app.contra-settlements.store'), ['client_id' => $client->id, 'supplier_id' => $supplier->id, 'amount' => 700, 'date' => '2026-04-01']);
        $s = ContraSettlement::firstOrFail();

        $this->post(route('app.contra-settlements.void', $s))->assertRedirect();

        $this->assertSame('void', $s->fresh()->status);
        $this->assertSame('sent', $i1->fresh()->status);
        $this->assertEquals(0, $i1->fresh()->amount_paid);
        $this->assertEquals(0, $i2->fresh()->amount_paid);
        $this->assertEquals(0, $b1->fresh()->amount_paid);
        $this->assertEquals(0, $b2->fresh()->amount_paid);
        $this->assertSame(1, JournalEntry::where('source_type', 'contra_settlement_reversal')->count());
    }

    public function test_other_companies_parties_are_rejected_and_pages_render(): void
    {
        [, $owner, $client, $supplier] = $this->world();
        $otherCo = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $otherClient = Client::create(['company_id' => $otherCo->id, 'client_code' => 'X', 'name' => 'X']);

        $this->actingAs($owner)->post(route('app.contra-settlements.store'), ['client_id' => $otherClient->id, 'supplier_id' => $supplier->id, 'amount' => 10, 'date' => '2026-04-01'])
            ->assertSessionHasErrors('client_id');

        $this->get(route('app.contra-settlements.index'))->assertOk();
        $this->get(route('app.contra-settlements.create', ['client_id' => $client->id, 'supplier_id' => $supplier->id]))->assertOk()->assertSee('800.00');
    }
}
