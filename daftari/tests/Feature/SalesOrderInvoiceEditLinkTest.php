<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesOrderInvoiceEditLinkTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'SO Co.', 'slug' => 'so-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Cli', 'client_code' => 'C1']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 100, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);

        return [$company, $owner, $client, $item];
    }

    private function makeConfirmed($client, $item): SalesOrder
    {
        $this->post(route('app.sales-orders.store'), [
            'client_id' => $client->id, 'order_date' => now()->toDateString(), 'customer_po' => 'PO-77',
            'items' => [['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 10, 'unit_price' => 100, 'vat_rate' => 15]],
        ])->assertSessionHasNoErrors();
        $order = SalesOrder::firstOrFail();
        $this->post(route('app.sales-orders.confirm', $order))->assertRedirect();

        return $order->fresh();
    }

    private function draftFromOrder(): array
    {
        [$company, $owner, $client, $item] = $this->setUpAll();
        $this->actingAs($owner);
        $order = $this->makeConfirmed($client, $item);
        $line = $order->items->first();
        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '10']])->assertSessionHasNoErrors();

        return [$order, $line, Invoice::firstOrFail(), $client, $item];
    }

    private function save(Invoice $invoice, $client, array $rows)
    {
        return $this->put(route('app.invoices.update', $invoice), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(), 'items' => $rows,
        ]);
    }

    private function row($item, $qty): array
    {
        return ['item_id' => $item->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => 100, 'vat_rate' => 15];
    }

    public function test_saving_the_draft_unchanged_keeps_the_order_fully_invoiced(): void
    {
        [$order, $line, $invoice, $client, $item] = $this->draftFromOrder();

        $this->save($invoice, $client, [$this->row($item, 10)])->assertSessionDoesntHaveErrors();

        $this->assertSame(0.0, $line->fresh()->remainingQuantity());
        $this->assertSame('invoiced', $order->fresh()->load('items')->fulfilmentStatus());
        $this->assertSame($line->id, (int) $invoice->fresh()->items()->first()->sales_order_item_id);
    }

    public function test_a_second_invoice_for_the_same_units_is_still_refused_after_an_edit(): void
    {
        [$order, $line, $invoice, $client, $item] = $this->draftFromOrder();
        $this->save($invoice, $client, [$this->row($item, 10)]);

        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '10']])->assertSessionHasErrors('qty');

        $this->assertSame(1, Invoice::count());
    }

    public function test_lowering_the_quantity_frees_the_difference_on_the_order(): void
    {
        [$order, $line, $invoice, $client, $item] = $this->draftFromOrder();

        $this->save($invoice, $client, [$this->row($item, 6)])->assertSessionDoesntHaveErrors();

        $this->assertSame(4.0, $line->fresh()->remainingQuantity());
    }

    public function test_raising_the_quantity_above_the_order_is_refused_and_nothing_changes(): void
    {
        [$order, $line, $invoice, $client, $item] = $this->draftFromOrder();

        $this->save($invoice, $client, [$this->row($item, 11)])->assertSessionHasErrors('items');

        $this->assertEqualsWithDelta(10.0, (float) $invoice->fresh()->items()->first()->quantity, 0.001);
        $this->assertSame($line->id, (int) $invoice->fresh()->items()->first()->sales_order_item_id);
    }

    public function test_raising_is_allowed_up_to_what_other_invoices_leave(): void
    {
        [$company, $owner, $client, $item] = $this->setUpAll();
        $this->actingAs($owner);
        $order = $this->makeConfirmed($client, $item);
        $line = $order->items->first();
        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '4']]);
        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '3']]);
        $first = Invoice::orderBy('id')->first();

        // 10 ordered, 3 on the other invoice, so this one may hold at most 7.
        $this->save($first, $client, [$this->row($item, 8)])->assertSessionHasErrors('items');
        $this->assertEqualsWithDelta(4.0, (float) $first->fresh()->items()->first()->quantity, 0.001);

        $this->save($first, $client, [$this->row($item, 7)])->assertSessionDoesntHaveErrors();
        $this->assertEqualsWithDelta(7.0, (float) $first->fresh()->items()->first()->quantity, 0.001);
        $this->assertSame(0.0, $line->fresh()->remainingQuantity());
    }

    public function test_removing_the_line_frees_its_quantity_and_a_new_unlinked_line_is_allowed(): void
    {
        [$order, $line, $invoice, $client, $item] = $this->draftFromOrder();

        $this->save($invoice, $client, [['description' => 'Freight', 'quantity' => 1, 'unit_price' => 50, 'vat_rate' => 15]])->assertSessionDoesntHaveErrors();

        $this->assertSame(10.0, $line->fresh()->remainingQuantity());
        $this->assertNull($invoice->fresh()->items()->first()->sales_order_item_id);
    }

    public function test_delivery_note_lines_follow_the_edited_invoice_line(): void
    {
        [$order, $line, $invoice, $client, $item] = $this->draftFromOrder();
        $invoiceLine = $invoice->items()->first();
        $note = app(\App\Services\DeliveryNoteService::class)->createFromInvoice($invoice, ['issue_date' => now()->toDateString()], [['invoice_item_id' => $invoiceLine->id, 'quantity' => 4]]);

        $this->save($invoice, $client, [$this->row($item, 10)])->assertSessionDoesntHaveErrors();

        $newLine = $invoice->fresh()->items()->first();
        $this->assertSame($newLine->id, (int) $note->items()->first()->invoice_item_id);
        $this->assertSame(6.0, $newLine->remainingQuantity());
    }
}
