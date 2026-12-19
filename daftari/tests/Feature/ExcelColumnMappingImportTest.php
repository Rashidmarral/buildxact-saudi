<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ExcelColumnMappingImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function owner(): User
    {
        $c = Company::create(['name' => 'Imp Co', 'slug' => 'imp-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
    }

    private function xlsx(array $rows, string $name = 'data.xlsx'): UploadedFile
    {
        $sheet = new Spreadsheet;
        $sheet->getActiveSheet()->fromArray($rows, null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        (new Xlsx($sheet))->save($path);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function csv(string $content, string $name = 'data.csv'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cs');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    public function test_an_excel_file_with_template_headers_imports_straight_away(): void
    {
        $u = $this->owner();
        $this->actingAs($u)->post(route('app.clients.import.store'), ['file' => $this->xlsx([['name', 'type', 'email'], ['Al Noor Trading', 'company', 'a@noor.test'], ['Sami', 'individual', '']])])
            ->assertRedirect(route('app.clients.import'));

        $this->assertSame(2, Client::where('company_id', $u->company_id)->count());
        $this->assertSame('individual', Client::where('name', 'Sami')->value('type'));
    }

    public function test_a_csv_with_template_headers_still_imports_directly(): void
    {
        $u = $this->owner();
        $this->actingAs($u)->post(route('app.suppliers.import.store'), ['file' => $this->csv("name,city\nGulf Steel,Riyadh\n")])->assertRedirect();

        $this->assertSame('Riyadh', Supplier::where('company_id', $u->company_id)->value('city'));
    }

    public function test_unfamiliar_headers_open_the_mapping_screen_then_import_with_the_chosen_columns(): void
    {
        $u = $this->owner();
        $resp = $this->actingAs($u)->post(route('app.items.import.store'), ['file' => $this->xlsx([['Product title', 'List price', 'Group'], ['Cement 50kg', 25, 'Building'], ['Rebar', 3400, 'Steel']])]);
        $resp->assertOk()->assertSee('Product title')->assertSee('List price');
        $this->assertSame(0, Item::where('company_id', $u->company_id)->count());

        preg_match('/name="token" value="([^"]+)"/', $resp->getContent(), $m);
        $token = $m[1];

        $this->actingAs($u)->post(route('app.items.import.store'), ['token' => $token, 'mapping' => ['name' => '0', 'unit_price' => '1', 'category' => '2']])
            ->assertRedirect(route('app.items.import'));

        $this->assertEquals(25.0, (float) Item::where('name', 'Cement 50kg')->value('unit_price'));
        $this->assertSame('Steel', Item::where('name', 'Rebar')->value('category'));
        $this->assertEmpty(Storage::disk('local')->files('imports/'.$u->company_id));
    }

    public function test_mapping_requires_the_required_columns(): void
    {
        $u = $this->owner();
        $resp = $this->actingAs($u)->post(route('app.clients.import.store'), ['file' => $this->csv("Customer,Mobile\nA,0512345678\n"), 'review_mapping' => '1']);
        $resp->assertOk();
        preg_match('/name="token" value="([^"]+)"/', $resp->getContent(), $m);

        $this->actingAs($u)->post(route('app.clients.import.store'), ['token' => $m[1], 'mapping' => ['phone' => '1']])->assertOk()->assertSee('Choose a column');
        $this->assertSame(0, Client::where('company_id', $u->company_id)->count());
    }

    public function test_a_token_from_another_company_or_a_bad_token_is_refused(): void
    {
        $a = $this->owner();
        $b = $this->owner();
        $resp = $this->actingAs($a)->post(route('app.clients.import.store'), ['file' => $this->csv("Customer\nA\n")]);
        preg_match('/name="token" value="([^"]+)"/', $resp->getContent(), $m);

        $this->actingAs($b)->post(route('app.clients.import.store'), ['token' => $m[1], 'mapping' => ['name' => '0']])
            ->assertRedirect(route('app.clients.import'));
        $this->assertSame(0, Client::where('company_id', $b->company_id)->count());

        $this->actingAs($b)->post(route('app.clients.import.store'), ['token' => '../../.env', 'mapping' => ['name' => '0']])->assertSessionHasErrors('token');
    }
}
