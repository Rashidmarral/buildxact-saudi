<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReprintCopyMarkTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(bool $setting): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'mark_reprints_as_copy' => $setting]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Acme']);
        $invoice = Invoice::forceCreate([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now(), 'due_date' => now()->addDays(10),
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);

        return [$user, $invoice];
    }

    public function test_first_download_is_the_original_and_later_ones_carry_the_mark(): void
    {
        [$user, $invoice] = $this->invoice(true);

        $seen = [];
        $this->mock(\App\Services\MpdfRenderer::class, function ($mock) use (&$seen) {
            $mock->shouldReceive('render')->andReturnUsing(function ($view, $data) use (&$seen) {
                $seen[] = $data;

                return 'pdf';
            });
        });

        $this->actingAs($user)->get(route('app.invoices.pdf', $invoice))->assertOk();
        $firstStamp = $invoice->fresh()->first_downloaded_at;
        $this->assertNotNull($firstStamp);
        $this->actingAs($user)->get(route('app.invoices.pdf', $invoice))->assertOk();

        $this->assertEquals($firstStamp, $invoice->fresh()->first_downloaded_at);
        $this->assertArrayNotHasKey('copyMark', $seen[0]);
        $this->assertTrue($seen[1]['copyMark']);

        $marked = view('documents.print.pdf', $invoice->pdfData() + ['copyMark' => true, 'embed' => fn ($path) => null])->render();
        $this->assertStringContainsString('COPY', $marked);
    }

    public function test_nothing_is_tracked_when_the_setting_is_off(): void
    {
        [$user, $invoice] = $this->invoice(false);

        $this->actingAs($user)->get(route('app.invoices.pdf', $invoice))->assertOk();
        $this->assertNull($invoice->fresh()->first_downloaded_at);
    }
}
