<?php

namespace App\Services\Privacy;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

/**
 * "Give me all my data": one ZIP with a CSV per table the company owns.
 *
 * Every table with a company_id column is exported automatically (so a table
 * added next year is covered without touching this class), plus the line
 * tables listed in CHILD_TABLES, which hang off a parent instead of carrying
 * company_id themselves. Columns that hold secrets (password hashes, tokens,
 * API keys, signing material) are never written, and neither are tables that
 * are infrastructure rather than company data.
 */
class CompanyDataExporter
{
    /** child table => [foreign key column, parent table] */
    public const CHILD_TABLES = [
        'invoice_items' => ['invoice_id', 'invoices'],
        'bill_items' => ['bill_id', 'bills'],
        'quotation_items' => ['quotation_id', 'quotations'],
        'journal_entry_lines' => ['journal_entry_id', 'journal_entries'],
        'credit_note_items' => ['credit_note_id', 'credit_notes'],
        'debit_note_items' => ['debit_note_id', 'debit_notes'],
        'purchase_order_items' => ['purchase_order_id', 'purchase_orders'],
        'sales_order_items' => ['sales_order_id', 'sales_orders'],
        'payment_voucher_lines' => ['payment_voucher_id', 'payment_vouchers'],
        'expense_claim_items' => ['expense_claim_id', 'expense_claims'],
        'goods_receipt_items' => ['goods_receipt_id', 'goods_receipts'],
        'delivery_note_items' => ['delivery_note_id', 'delivery_notes'],
        'recurring_invoice_items' => ['recurring_invoice_id', 'recurring_invoices'],
        'purchase_return_items' => ['purchase_return_id', 'purchase_returns'],
        'client_contacts' => ['client_id', 'clients'],
        'supplier_contacts' => ['supplier_id', 'suppliers'],
        'item_units' => ['item_id', 'items'],
    ];

    /** Tables that are plumbing, not the company's business data. */
    private const SKIP_TABLES = [
        'sessions', 'jobs', 'failed_jobs', 'job_batches', 'cache', 'cache_locks', 'migrations',
        'personal_access_tokens', 'password_reset_tokens', 'phone_otps', 'api_usage_counters',
        'webhook_deliveries', 'payment_gateway_webhook_events',
    ];

    /** Column names that must never leave the system. */
    private const SECRET_COLUMN = '/password|secret|token|api_?key|private_?key|remember|otp|two_factor|csid|certificate|credential|signature|webhook_key|smtp_pass/i';

    /** @return array{path: string, tables: int, rows: int} path is a temp ZIP the caller must delete */
    public function export(Company $company): array
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'co-export-');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::OVERWRITE);

        $tmpFiles = [];
        $tables = 0;
        $rows = 0;

        foreach ($this->plan() as $table => $scope) {
            $columns = array_values(array_filter(Schema::getColumnListing($table), fn ($c) => ! preg_match(self::SECRET_COLUMN, $c)));
            if (! $columns) {
                continue;
            }

            $query = DB::table($table)->select($columns);
            if ($scope['type'] === 'company') {
                $query->where($table === 'companies' ? 'id' : 'company_id', $company->id);
            } else {
                [$fk, $parent] = $scope['child'];
                $query->whereIn($fk, DB::table($parent)->where('company_id', $company->id)->select('id'));
            }

            $file = tempnam(sys_get_temp_dir(), 'co-csv-');
            $tmpFiles[] = $file;
            $out = fopen($file, 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads Arabic correctly
            fputcsv($out, $columns);
            $count = 0;
            foreach ($query->cursor() as $row) {
                fputcsv($out, array_map([$this, 'cell'], (array) $row));
                $count++;
            }
            fclose($out);

            if ($count === 0) {
                continue;
            }
            $zip->addFile($file, $table.'.csv');
            $tables++;
            $rows += $count;
        }

        $zip->addFromString('README.txt', "Data export for {$company->name}\nGenerated: ".now()->toDateTimeString()."\nOne CSV per table (UTF-8). Secrets such as password hashes, API tokens and signing keys are never included.\n");
        $zip->close();
        foreach ($tmpFiles as $f) {
            @unlink($f);
        }

        return ['path' => $zipPath, 'tables' => $tables, 'rows' => $rows];
    }

    /** @return array<string, array{type: string, child?: array{0: string, 1: string}}> */
    private function plan(): array
    {
        $plan = [];
        foreach (Schema::getTableListing(null, false) as $table) {
            if (in_array($table, self::SKIP_TABLES, true)) {
                continue;
            }
            if ($table === 'companies' || Schema::hasColumn($table, 'company_id')) {
                $plan[$table] = ['type' => 'company'];
            }
        }
        foreach (self::CHILD_TABLES as $child => $def) {
            if (! isset($plan[$child]) && Schema::hasTable($child) && Schema::hasTable($def[1])) {
                $plan[$child] = ['type' => 'child', 'child' => $def];
            }
        }
        ksort($plan);

        return $plan;
    }

    /** CSV/formula-injection guard, same rule as the other exports. */
    private function cell($v)
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
    }
}
