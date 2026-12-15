<?php

namespace Tests\Feature;

use App\Mail\RfqMail;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Rfq;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RfqTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $c = Company::create(['name' => 'Rfq Co', 'slug' => 'rfq-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);
        $s1 = Supplier::create(['company_id' => $c->id, 'supplier_code' => 'S1', 'name' => 'Gulf Steel', 'email' => 'steel@example.test']);
        $s2 = Supplier::create(['company_id' => $c->id, 'supplier_code' => 'S2', 'name' => 'Najd Metals', 'email' => null]);
        $s3 = Supplier::create(['company_id' => $c->id, 'supplier_code' => 'S3', 'name' => 'Red Sea Supply', 'email' => 'red@example.test']);

        return [$c, $u, $s1, $s2, $s3];
    }

    private function create(array $suppliers, array $extra = []): Rfq
    {
        $this->post(route('app.rfqs.store'), array_merge([
            'title' => 'Rebar and cement',
            'items' => [
                ['description' => 'Rebar 12mm', 'quantity' => 100],
                ['description' => 'Cement 50kg', 'quantity' => 50],
            ],
            'suppliers' => array_map(fn ($s) => $s->id, $suppliers),
        ], $extra))->assertRedirect();

        return Rfq::latest('id')->firstOrFail();
    }

    public function test_create_numbers_the_request_and_invites_the_suppliers(): void
    {
        [, , $s1, $s2] = $this->world();
        $rfq = $this->create([$s1, $s2]);

        $this->assertSame('RFQ-00001', $rfq->rfq_number);
        $this->assertSame('draft', $rfq->status);
        $this->assertCount(2, $rfq->items);
        $this->assertCount(2, $rfq->invitations);
        $this->assertSame('RFQ-00002', $this->create([$s1])->rfq_number);
    }

    public function test_send_emails_only_suppliers_with_an_address_and_names_the_rest(): void
    {
        Mail::fake();
        [, , $s1, $s2] = $this->world();
        $rfq = $this->create([$s1, $s2]);

        $this->post(route('app.rfqs.send', $rfq))->assertRedirect()->assertSessionHas('status');

        Mail::assertQueued(RfqMail::class, 1);
        $this->assertSame('sent', $rfq->fresh()->status);
        $this->assertStringContainsString('Najd Metals', session('status'));
        $this->assertNotNull($rfq->invitations()->where('supplier_id', $s1->id)->first()->emailed_at);
        $this->assertNull($rfq->invitations()->where('supplier_id', $s2->id)->first()->emailed_at);
    }

    public function test_quotes_are_compared_and_the_lowest_complete_total_is_flagged(): void
    {
        [, , $s1, $s2, $s3] = $this->world();
        $rfq = $this->create([$s1, $s2, $s3]);
        [$rebar, $cement] = $rfq->items->all();
        [$i1, $i2, $i3] = $rfq->invitations->all();

        $this->post(route('app.rfqs.quote', [$rfq, $i1]), ['prices' => [$rebar->id => 10, $cement->id => 20]])->assertRedirect();      // 1000 + 1000 = 2000
        $this->post(route('app.rfqs.quote', [$rfq, $i2]), ['prices' => [$rebar->id => 9, $cement->id => 21]])->assertRedirect();       // 900 + 1050 = 1950
        $this->post(route('app.rfqs.quote', [$rfq, $i3]), ['prices' => [$rebar->id => 1]])->assertRedirect();                          // cheap but incomplete

        $cmp = $rfq->fresh()->comparison();

        $this->assertEquals(2000.0, $cmp['rows'][$i1->id]['total']);
        $this->assertEquals(1950.0, $cmp['rows'][$i2->id]['total']);
        $this->assertFalse($cmp['rows'][$i3->id]['complete']);
        $this->assertSame($i2->id, $cmp['lowest_invite_id'], 'an incomplete quote can never be the lowest total');
        $this->assertSame($i3->id, $cmp['lowest_line'][$rebar->id]);
        $this->assertSame($i1->id, $cmp['lowest_line'][$cement->id]);
        $this->get(route('app.rfqs.show', $rfq))->assertOk()->assertSee('Gulf Steel')->assertSee('Lowest complete quote');
    }

    public function test_quote_rules(): void
    {
        [$c, , $s1, $s2] = $this->world();
        $rfq = $this->create([$s1]);
        $other = $this->create([$s2]);
        $invite = $rfq->invitations->first();
        $line = $rfq->items->first();

        $this->post(route('app.rfqs.quote', [$rfq, $invite]), ['prices' => [$line->id => '']])->assertSessionHasErrors('prices');
        $this->post(route('app.rfqs.quote', [$rfq, $other->invitations->first()]), ['prices' => [$line->id => 5]])->assertNotFound();
        $this->post(route('app.rfqs.quote', [$rfq, $invite]), ['prices' => [$other->items->first()->id => 5]])->assertSessionHasErrors('prices');
        $this->post(route('app.rfqs.quote', [$rfq, $invite]), ['prices' => [$line->id => -3]])->assertSessionHasErrors('prices.'.$line->id);
    }

    public function test_awarding_opens_a_prefilled_order_and_saving_it_closes_the_request_and_converts_the_requisition(): void
    {
        [$c, $u, $s1, $s2] = $this->world();
        $req = PurchaseRequisition::create(['company_id' => $c->id, 'requested_by' => $u->id, 'requisition_number' => 'PR-1', 'status' => 'approved']);
        $rfq = $this->create([$s1, $s2], ['purchase_requisition_id' => $req->id]);
        [$rebar, $cement] = $rfq->items->all();
        $win = $rfq->invitations->firstWhere('supplier_id', $s1->id);

        $this->post(route('app.rfqs.quote', [$rfq, $win]), ['prices' => [$rebar->id => 10, $cement->id => 20], 'quote_reference' => 'Q-77'])->assertRedirect();

        $this->post(route('app.rfqs.award', $rfq), ['invite_id' => $win->id])->assertRedirect(route('app.purchase-orders.create', ['from_rfq' => $rfq->id, 'rfq_supplier' => $win->id]));

        $form = $this->get(route('app.purchase-orders.create', ['from_rfq' => $rfq->id, 'rfq_supplier' => $win->id]))->assertOk();
        $form->assertSee('Rebar 12mm')->assertSee('Q-77')->assertSee('from_rfq_id', false)->assertSee('from_requisition_id', false);
        $this->assertSame('draft', $rfq->fresh()->status, 'viewing the form alone changes nothing');
        $this->assertNull($rfq->fresh()->purchase_order_id);

        $this->post(route('app.purchase-orders.store'), [
            'supplier_id' => $s1->id, 'order_date' => now()->toDateString(), 'quotation_reference' => 'Q-77', 'from_rfq_id' => $rfq->id, 'from_requisition_id' => $req->id,
            'items' => [['description' => 'Rebar 12mm', 'quantity' => 100, 'unit_price' => 10, 'vat_rate' => 15]],
        ])->assertRedirect();

        $order = PurchaseOrder::firstOrFail();
        $fresh = $rfq->fresh();
        $this->assertSame('awarded', $fresh->status);
        $this->assertSame($s1->id, $fresh->awarded_supplier_id);
        $this->assertSame($order->id, $fresh->purchase_order_id);
        $this->assertSame('converted', $req->fresh()->status);
    }

    public function test_only_a_supplier_that_quoted_can_be_awarded_and_closed_requests_lock(): void
    {
        [, , $s1, $s2] = $this->world();
        $rfq = $this->create([$s1, $s2]);
        $invite = $rfq->invitations->first();

        $this->post(route('app.rfqs.award', $rfq), ['invite_id' => $invite->id])->assertSessionHasErrors('rfq');

        $this->post(route('app.rfqs.cancel', $rfq))->assertRedirect();
        $this->assertSame('cancelled', $rfq->fresh()->status);
        $this->post(route('app.rfqs.quote', [$rfq, $invite]), ['prices' => [$rfq->items->first()->id => 5]])->assertSessionHasErrors('rfq');
        $this->put(route('app.rfqs.update', $rfq), ['title' => 'x', 'items' => [['description' => 'a', 'quantity' => 1]], 'suppliers' => [$s1->id]])->assertSessionHasErrors('rfq');
        $this->delete(route('app.rfqs.destroy', $rfq))->assertSessionHasErrors('rfq');
    }

    public function test_a_draft_can_be_edited_and_deleted_and_other_companies_are_blocked(): void
    {
        [, , $s1, $s2] = $this->world();
        $rfq = $this->create([$s1, $s2]);

        $this->put(route('app.rfqs.update', $rfq), ['title' => 'Renamed', 'items' => [['description' => 'Only item', 'quantity' => 3]], 'suppliers' => [$s1->id]])->assertRedirect();
        $fresh = $rfq->fresh()->load('items', 'invitations');
        $this->assertSame('Renamed', $fresh->title);
        $this->assertCount(1, $fresh->items);
        $this->assertCount(1, $fresh->invitations);

        $otherCompany = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = Rfq::withoutGlobalScopes()->create(['company_id' => $otherCompany->id, 'rfq_number' => 'RFQ-00001', 'title' => 'Theirs']);
        $this->get(route('app.rfqs.show', $theirs))->assertNotFound();

        $this->delete(route('app.rfqs.destroy', $rfq))->assertRedirect(route('app.rfqs.index'));
        $this->assertNull(Rfq::find($rfq->id));
    }

    public function test_a_supplier_from_another_company_is_rejected(): void
    {
        [$c, , $s1] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Supplier::create(['company_id' => $other->id, 'supplier_code' => 'X', 'name' => 'Foreign']);

        $this->post(route('app.rfqs.store'), ['title' => 'x', 'items' => [['description' => 'a', 'quantity' => 1]], 'suppliers' => [$foreign->id]])->assertSessionHasErrors('suppliers.0');
    }
}
