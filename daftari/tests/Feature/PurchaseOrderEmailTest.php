<?php

namespace Tests\Feature;

use App\Mail\PurchaseOrderMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PurchaseOrderEmailTest extends TestCase
{
    use RefreshDatabase;

    private function make(string $status, ?string $email): array
    {
        $company = Company::create(['name' => 'PO Co', 'slug' => 'po-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sup = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S1', 'name' => 'Vendor', 'email' => $email]);
        $po = PurchaseOrder::forceCreate(['company_id' => $company->id, 'supplier_id' => $sup->id, 'created_by' => $owner->id, 'po_number' => 'PO-1',
            'status' => $status, 'order_date' => '2027-03-01', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115]);

        return [$owner, $po];
    }

    public function test_approved_order_is_emailed_with_pdf_and_recorded(): void
    {
        Mail::fake();
        [$owner, $po] = $this->make('approved', 'vendor@example.com');

        $this->actingAs($owner)->post(route('app.purchase-orders.email', $po))->assertSessionHas('status');

        Mail::assertQueued(PurchaseOrderMail::class, fn ($m) => $m->hasTo('vendor@example.com') && count($m->attachments()) === 1);
        $this->assertStringContainsString('PO-1', (new PurchaseOrderMail($po, '%PDF'))->render());
        $po->refresh();
        $this->assertSame('vendor@example.com', $po->emailed_to);
        $this->assertNotNull($po->emailed_at);
    }

    public function test_draft_or_supplier_without_email_is_refused_and_nothing_is_sent(): void
    {
        Mail::fake();
        [$owner, $draft] = $this->make('draft', 'v@example.com');
        $this->actingAs($owner)->post(route('app.purchase-orders.email', $draft))->assertSessionHasErrors('email');

        [$owner2, $noEmail] = $this->make('approved', null);
        $this->actingAs($owner2)->post(route('app.purchase-orders.email', $noEmail))->assertSessionHasErrors('email');

        Mail::assertNothingQueued();
        Mail::assertNothingSent();
        $this->assertNull($noEmail->fresh()->emailed_at);
    }
}
