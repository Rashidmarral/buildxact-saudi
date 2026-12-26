<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Salesperson;
use App\Models\SalespersonTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesTargetTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $company = Company::create(['name' => 'ST Co', 'slug' => 'st-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Cl']);
        $ali = Salesperson::create(['company_id' => $company->id, 'name' => 'Ali', 'commission_rate' => 2, 'is_active' => true]);
        $sara = Salesperson::create(['company_id' => $company->id, 'name' => 'Sara', 'commission_rate' => 2, 'is_active' => true]);
        $this->actingAs($owner);

        return [$company, $owner, $client, $ali, $sara];
    }

    private function inv(Company $c, Client $cl, ?int $sp, string $no, string $date, float $subtotal, string $status = 'sent', float $discount = 0, bool $imported = false): Invoice
    {
        return Invoice::forceCreate(['company_id' => $c->id, 'client_id' => $cl->id, 'salesperson_id' => $sp, 'invoice_number' => $no, 'status' => $status, 'issue_date' => $date, 'currency' => 'SAR', 'subtotal' => $subtotal, 'discount_total' => $discount, 'vat_total' => 0, 'total' => $subtotal - $discount, 'is_imported' => $imported]);
    }

    public function test_targets_are_saved_per_month_and_cleared_when_emptied(): void
    {
        [$company, , , $ali, $sara] = $this->world();

        $this->post(route('app.salespersons.targets.save'), ['year' => 2027, 'targets' => [$ali->id => [1 => '1000', 2 => '2000'], $sara->id => [1 => '500']]])->assertSessionHasNoErrors();
        $this->assertSame(3, SalespersonTarget::count());

        $this->post(route('app.salespersons.targets.save'), ['year' => 2027, 'targets' => [$ali->id => [1 => '1500', 2 => '']]])->assertSessionHasNoErrors();
        $this->assertSame(2, SalespersonTarget::count());
        $this->assertEquals(1500.0, (float) SalespersonTarget::where('salesperson_id', $ali->id)->where('month', 1)->value('amount'));
        $this->get(route('app.salespersons.targets.edit', ['year' => 2027]))->assertOk()->assertSee('Ali');
    }

    public function test_achievement_uses_net_sales_less_credit_notes_and_ignores_drafts_and_imports(): void
    {
        [$company, , $client, $ali, $sara] = $this->world();
        SalespersonTarget::create(['company_id' => $company->id, 'salesperson_id' => $ali->id, 'year' => 2027, 'month' => 3, 'amount' => 1000]);
        SalespersonTarget::create(['company_id' => $company->id, 'salesperson_id' => $ali->id, 'year' => 2027, 'month' => 4, 'amount' => 1000]);
        SalespersonTarget::create(['company_id' => $company->id, 'salesperson_id' => $sara->id, 'year' => 2027, 'month' => 3, 'amount' => 400]);

        $a = $this->inv($company, $client, $ali->id, 'I-1', '2027-03-05', 900, 'sent', 100);        // net 800
        $this->inv($company, $client, $ali->id, 'I-2', '2027-03-20', 500);                           // 500
        $this->inv($company, $client, $ali->id, 'I-3', '2027-03-21', 700, 'draft');                 // ignored
        $this->inv($company, $client, $ali->id, 'I-4', '2027-03-22', 700, 'sent', 0, true);          // imported: ignored
        $this->inv($company, $client, $ali->id, 'I-5', '2027-04-02', 300);                           // April
        $this->inv($company, $client, $sara->id, 'I-6', '2027-03-11', 200);
        $this->inv($company, $client, null, 'I-7', '2027-03-12', 999);                               // no salesperson
        CreditNote::forceCreate(['company_id' => $company->id, 'invoice_id' => $a->id, 'client_id' => $client->id, 'credit_note_number' => 'CN-1', 'issue_date' => '2027-03-25', 'status' => 'issued', 'subtotal' => 100, 'vat_total' => 0, 'total' => 100, 'currency' => 'SAR']);

        $march = $this->get(route('app.salespersons.targets', ['year' => 2027, 'period' => 'm3']))->assertOk()->viewData('rows')->keyBy(fn ($r) => $r['person']->name);
        $this->assertEquals(1000.0, $march['Ali']['target']);
        $this->assertEquals(1200.0, $march['Ali']['actual']);   // 800 + 500 - 100 credit
        $this->assertEquals(120.0, $march['Ali']['pct']);
        $this->assertEquals(400.0, $march['Sara']['target']);
        $this->assertEquals(200.0, $march['Sara']['actual']);
        $this->assertEquals(50.0, $march['Sara']['pct']);

        $q1 = $this->get(route('app.salespersons.targets', ['year' => 2027, 'period' => 'q1']))->viewData('rows')->keyBy(fn ($r) => $r['person']->name);
        $this->assertEquals(1000.0, $q1['Ali']['target']);       // only March is set in Q1
        $q2 = $this->get(route('app.salespersons.targets', ['year' => 2027, 'period' => 'q2']))->viewData('rows')->keyBy(fn ($r) => $r['person']->name);
        $this->assertEquals(1000.0, $q2['Ali']['target']);
        $this->assertEquals(300.0, $q2['Ali']['actual']);
        $this->assertArrayNotHasKey('Sara', $q2->all());          // nothing in Q2

        $year = $this->get(route('app.salespersons.targets', ['year' => 2027]))->viewData('rows')->keyBy(fn ($r) => $r['person']->name);
        $this->assertEquals(2000.0, $year['Ali']['target']);
        $this->assertEquals(1500.0, $year['Ali']['actual']);
    }

    public function test_another_companys_salesperson_cannot_be_targeted(): void
    {
        [$company] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Salesperson::create(['company_id' => $other->id, 'name' => 'Foreign', 'commission_rate' => 1, 'is_active' => true]);

        $this->post(route('app.salespersons.targets.save'), ['year' => 2027, 'targets' => [$foreign->id => [1 => '999']]])->assertSessionHasNoErrors();
        $this->assertSame(0, SalespersonTarget::withoutGlobalScopes()->count());
    }

    public function test_page_renders_with_no_data(): void
    {
        $this->world();
        $this->get(route('app.salespersons.targets'))->assertOk()->assertSee('Set targets');
    }
}
