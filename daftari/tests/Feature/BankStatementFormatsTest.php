<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\User;
use App\Support\BankStatementParsers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class BankStatementFormatsTest extends TestCase
{
    use RefreshDatabase;

    private function reconciliation(): array
    {
        $company = Company::create(['name' => 'Fmt Co.', 'slug' => 'fmt-'.uniqid()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $rec = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bank->id, 'statement_date' => '2026-06-30',
            'statement_ending_balance' => 0, 'status' => 'in_progress', 'created_by' => $owner->id,
        ]);

        return [$owner, $rec];
    }

    private function xlsx(array $rows): UploadedFile
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $v) {
                $sheet->setCellValue([$c + 1, $r + 1], $v);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'stmt').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'statement.xlsx', null, null, true);
    }

    private function mt940(): string
    {
        return <<<'MT'
:20:STMT0001
:25:SA0380000000608010167519
:28C:1/1
:60F:C260601SAR1000,00
:61:2606020602C500,00NTRFNONREF//BANKREF1
:86:SALARY PAYMENT ACME CO
:61:2606030603D120,50NCHQ4521
:86:?20Supplier payment?21invoice 88
:61:260605D75,25NMSC//FEE9
:86:MONTHLY ACCOUNT FEE
:62F:C260630SAR1304,25
-}
MT;
    }

    private function ofx(): string
    {
        return <<<'OFX'
OFXHEADER:100
DATA:OFXSGML
<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST>
<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>20260610120000<TRNAMT>1500.00<FITID>A1<NAME>Customer A<MEMO>Invoice 10</STMTTRN>
<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260611<TRNAMT>-230.75<FITID>A2<NAME>Stationery</STMTTRN>
</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>
OFX;
    }

    public function test_mt940_is_parsed_with_signs_dates_references_and_narratives(): void
    {
        $rows = BankStatementParsers::parseMt940($this->mt940());

        $this->assertCount(3, $rows);
        $this->assertSame(['2026-06-02', '500.00', 'SALARY PAYMENT ACME CO'], [$rows[0]['date'], $rows[0]['amount'], $rows[0]['description']]);
        $this->assertSame('BANKREF1', $rows[0]['reference']);
        $this->assertSame(['2026-06-03', '-120.50'], [$rows[1]['date'], $rows[1]['amount']]);
        $this->assertSame('Supplier payment invoice 88', $rows[1]['description']);
        $this->assertSame('-75.25', $rows[2]['amount']);
    }

    public function test_ofx_is_parsed_including_sgml_without_closing_tags(): void
    {
        $rows = BankStatementParsers::parseOfx($this->ofx());

        $this->assertCount(2, $rows);
        $this->assertSame(['2026-06-10', '1500.00', 'Customer A - Invoice 10', 'A1'], [$rows[0]['date'], $rows[0]['amount'], $rows[0]['description'], $rows[0]['reference']]);
        $this->assertSame(['2026-06-11', '-230.75'], [$rows[1]['date'], $rows[1]['amount']]);
    }

    public function test_excel_with_debit_and_credit_columns_and_a_title_block_is_parsed(): void
    {
        $file = $this->xlsx([
            ['Account statement', '', '', '', ''],
            ['Customer: Fmt Co.', '', '', '', ''],
            ['Date', 'Description', 'Reference', 'Debit', 'Credit'],
            ['2026-06-02', 'Customer payment', 'R1', '', 2000],
            ['03/06/2026', 'Rent', 'R2', 500, ''],
            ['Total', '', '', 500, 2000],
        ]);

        $rows = BankStatementParsers::parseSpreadsheet($file);

        $this->assertCount(2, $rows);
        $this->assertSame(['2026-06-02', '2000.00', 'Customer payment', 'R1'], [$rows[0]['date'], $rows[0]['amount'], $rows[0]['description'], $rows[0]['reference']]);
        $this->assertSame(['2026-06-03', '-500.00'], [$rows[1]['date'], $rows[1]['amount']]);
    }

    public function test_excel_with_a_single_signed_amount_column_and_arabic_headers(): void
    {
        $file = $this->xlsx([
            ['التاريخ', 'البيان', 'المبلغ'],
            ['2026-07-01', 'إيداع نقدي', 750.5],
            ['2026-07-02', 'سحب', -100],
        ]);

        $rows = BankStatementParsers::parseSpreadsheet($file);

        $this->assertCount(2, $rows);
        $this->assertSame('750.50', $rows[0]['amount']);
        $this->assertSame('-100.00', $rows[1]['amount']);
        $this->assertSame('إيداع نقدي', $rows[0]['description']);
    }

    public function test_each_format_imports_through_the_reconciliation_screen_and_reimport_skips_duplicates(): void
    {
        [$owner, $rec] = $this->reconciliation();
        $route = route('app.bank-reconciliations.import', $rec);

        $this->actingAs($owner)->post($route, ['file' => UploadedFile::fake()->createWithContent('june.sta', $this->mt940())])->assertSessionHasNoErrors();
        $this->assertSame(3, $rec->lines()->count());

        $this->post($route, ['file' => UploadedFile::fake()->createWithContent('june.ofx', $this->ofx())])->assertSessionHasNoErrors();
        $this->assertSame(5, $rec->lines()->count());

        $this->post($route, ['file' => UploadedFile::fake()->createWithContent('june.ofx', $this->ofx())])->assertSessionHasNoErrors();
        $this->assertSame(5, $rec->lines()->count(), 're-importing must not duplicate lines');

        $this->post($route, ['file' => $this->xlsx([['Date', 'Description', 'Amount'], ['2026-06-20', 'Excel line', 42]])])->assertSessionHasNoErrors();
        $this->assertSame(6, $rec->lines()->count());
    }

    public function test_an_unreadable_or_headerless_file_is_reported_not_silently_ignored(): void
    {
        [$owner, $rec] = $this->reconciliation();
        $route = route('app.bank-reconciliations.import', $rec);

        $this->actingAs($owner)->post($route, ['file' => $this->xlsx([['foo', 'bar'], ['x', 'y']])])->assertSessionHasErrors('file');
        $this->post($route, ['file' => UploadedFile::fake()->createWithContent('bad.xlsx', 'not a workbook')])->assertSessionHasErrors('file');
        $this->assertSame(0, $rec->lines()->count());
    }

    public function test_a_plain_txt_file_holding_mt940_is_detected_by_content(): void
    {
        [$owner, $rec] = $this->reconciliation();

        $this->actingAs($owner)->post(route('app.bank-reconciliations.import', $rec), ['file' => UploadedFile::fake()->createWithContent('export.txt', $this->mt940())])->assertSessionHasNoErrors();
        $this->assertSame(3, $rec->lines()->count());
    }
}
