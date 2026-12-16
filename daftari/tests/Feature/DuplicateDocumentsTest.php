<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuplicateDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $c = Company::create(['name' => 'Dup Co', 'slug' => 'dup-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);

        return [$c, $u, Supplier::create(['company_id' => $c->id, 'supplier_code' => 'S1', 'name' => 'Gulf Steel']), Client::create(['company_id' => $c->id, 'client_code' => 'C1', 'name' => 'Acme'])];
    }

    public function test_duplicating_a_bill_prefills_the_create_form_and_saves_nothing(): void
    {
        [$c, , $s] = $this->world();
        $bill = Bill::create(['company_id' => $c->id, 'supplier_id' => $s->id, 'bill_number' => 'BILL-1', 'supplier_reference' => 'INV-77', 'status' => 'posted', 'bill_date' => '2026-01-05', 'currency' => 'SAR', 'notes' => 'Monthly rebar', 'subtotal' => 200, 'vat_total' => 30, 'total' => 230]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'Rebar 12mm', 'quantity' => 4, 'unit_price' => 50, 'vat_rate' => 15, 'vat_amount' => 30, 'line_total' => 230]);

        $this->get(route('app.bills.duplicate', $bill))->assertRedirect(route('app.bills.create'));
        $page = $this->get(route('app.bills.create'));

        $page->assertOk()->assertSee('Rebar 12mm')->assertSee('Monthly rebar')->assertSee('Copied from bill BILL-1');
        $this->assertStringNotContainsString('INV-77', $page->getContent(), "the supplier's own invoice reference must not be copied");
        $this->assertSame(1, Bill::count());
    }

    public function test_a_plain_new_bill_form_is_unchanged(): void
    {
        $this->world();
        $this->get(route('app.bills.create'))->assertOk()->assertDontSee('Copied from');
    }

    public function test_duplicating_a_purchase_order_prefills_supplier_and_lines(): void
    {
        [$c, , $s] = $this->world();
        $po = PurchaseOrder::create(['company_id' => $c->id, 'supplier_id' => $s->id, 'po_number' => 'PO-9', 'status' => 'approved', 'order_date' => '2026-01-02', 'notes' => 'Standing order', 'subtotal' => 300, 'vat_total' => 45, 'total' => 345]);
        PurchaseOrderItem::create(['purchase_order_id' => $po->id, 'description' => 'Cement 50kg', 'quantity' => 30, 'unit_price' => 10, 'vat_rate' => 15, 'vat_amount' => 45, 'line_total' => 345]);

        $page = $this->get(route('app.purchase-orders.create', ['duplicate' => $po->id]));

        $page->assertOk()->assertSee('Cement 50kg')->assertSee('Standing order');
        $this->assertSame(1, PurchaseOrder::count());
        $this->get(route('app.purchase-orders.show', $po))->assertSee('duplicate='.$po->id, false);
    }

    public function test_duplicating_a_sales_order_prefills_client_and_lines(): void
    {
        [$c, , , $client] = $this->world();
        $item = Item::create(['company_id' => $c->id, 'name' => 'Beam', 'unit_price' => 100]);
        $so = SalesOrder::create(['company_id' => $c->id, 'client_id' => $client->id, 'order_number' => 'SO-5', 'status' => 'confirmed', 'order_date' => '2026-01-03', 'currency' => 'SAR', 'notes' => 'Repeat order', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115]);
        SalesOrderItem::create(['sales_order_id' => $so->id, 'item_id' => $item->id, 'description' => 'Beam special', 'quantity' => 2, 'unit_price' => 50, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 115]);

        $this->get(route('app.sales-orders.duplicate', $so))->assertRedirect(route('app.sales-orders.create'));
        $this->get(route('app.sales-orders.create'))->assertOk()->assertSee('Beam special')->assertSee('Repeat order')->assertSee('Copied from sales order SO-5');
        $this->assertSame(1, SalesOrder::count());
    }

    public function test_duplicating_an_expense_prefills_the_form(): void
    {
        [$c] = $this->world();
        $e = Expense::create(['company_id' => $c->id, 'expense_number' => 'EXP-1', 'vendor_name' => 'Al Madina Fuel', 'description' => 'Fuel for van', 'amount' => 100, 'gross_amount' => 115, 'vat_amount' => 15, 'expense_date' => '2026-01-04', 'status' => 'approved']);

        $this->get(route('app.expenses.create', ['duplicate' => $e->id]))->assertOk()->assertSee('Al Madina Fuel')->assertSee('Fuel for van')->assertSee('115');
        $this->assertSame(1, Expense::count());
    }

    public function test_another_companys_document_cannot_be_copied(): void
    {
        $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = Supplier::create(['company_id' => $other->id, 'supplier_code' => 'X', 'name' => 'Foreign']);
        $bill = Bill::withoutGlobalScopes()->create(['company_id' => $other->id, 'supplier_id' => $theirs->id, 'bill_number' => 'B-X', 'status' => 'posted', 'bill_date' => '2026-01-05', 'currency' => 'SAR', 'subtotal' => 1, 'vat_total' => 0, 'total' => 1]);

        $this->get(route('app.bills.duplicate', $bill))->assertNotFound();
    }
}
