<?php

namespace App\Http\Controllers\User\Concerns;

use App\Support\CsvImporter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ImportsCsv
{
    /**
     * Runs a CSV import row by row rather than all-or-nothing: one bad row
     * (missing name, invalid VAT format, ...) is skipped and reported, not
     * a reason to reject the whole file. $mapRow validates/normalizes a
     * raw CSV row into model-ready data (throwing ValidationException on
     * bad input); $createRow persists it.
     *
     * $maxRows caps how many rows get created — used to stop partway
     * through the file once a plan limit would be exceeded, rather than
     * creating an unbounded number of records the plan doesn't allow.
     */
    protected function runCsvImport(UploadedFile $file, Closure $mapRow, Closure $createRow, ?int $maxRows = null): array
    {
        return $this->runRowImport(CsvImporter::parse($file), $mapRow, $createRow, $maxRows);
    }

    /**
     * The same one-bad-row-skipped-and-reported, not-all-or-nothing loop
     * runCsvImport() always ran, pulled out so a non-CSV source (a PDF
     * statement's best-effort parsed rows, say) can reuse the exact same
     * per-row validation/error-collection behavior instead of duplicating
     * it.
     */
    protected function runRowImport(array $rows, Closure $mapRow, Closure $createRow, ?int $maxRows = null): array
    {
        $imported = 0;
        $errors = [];

        foreach ($rows as $index => $row) {
            $lineNumber = $index + 2; // +1 for header row, +1 for 1-based line numbers

            if ($maxRows !== null && $imported >= $maxRows) {
                $errors[] = __('Row :line: skipped — plan limit reached.', ['line' => $lineNumber]);

                continue;
            }

            try {
                $data = $mapRow($row);
                $createRow($data);
                $imported++;
            } catch (ValidationException $e) {
                $errors[] = __('Row :line: :error', ['line' => $lineNumber, 'error' => collect($e->errors())->flatten()->first()]);
            }
        }

        return ['imported' => $imported, 'total' => count($rows), 'errors' => $errors];
    }

    /**
     * Excel and column mapping for the simple list imports. Returns the rows
     * (keyed by the target field names in $columns) when the import can run, or
     * a view response asking the user to map the file's columns to the fields.
     *
     * Step 1 posts a file. If every required column is found by name (or a
     * common alias) and the user didn't ask to review the mapping, it runs
     * straight away, so a template-shaped CSV behaves exactly as before.
     * Otherwise the file is parked on disk and the mapping screen posts back
     * with a token and the chosen columns.
     *
     * @param  array<int, array{key:string,label:string,required:bool}>  $columns
     * @return array|\Illuminate\Contracts\View\View|\Illuminate\Http\RedirectResponse
     */
    protected function resolveImportRows(Request $request, array $columns, string $action, string $backUrl, string $title)
    {
        $companyId = (int) Auth::user()->company_id;
        $dir = 'imports/'.$companyId;

        if ($request->filled('token')) {
            $request->validate(['token' => ['required', 'regex:/^[a-f0-9\-]{36}\.(csv|txt|xlsx|xls)$/'], 'mapping' => ['required', 'array']]);
            $path = $dir.'/'.$request->input('token');

            if (! Storage::disk('local')->exists($path)) {
                return redirect($backUrl)->withErrors(['file' => __('The uploaded file has expired. Please upload it again.')]);
            }

            $mapping = [];
            foreach ($columns as $column) {
                $index = $request->input('mapping.'.$column['key']);
                $mapping[$column['key']] = ($index === null || $index === '') ? null : (int) $index;

                if ($column['required'] && $mapping[$column['key']] === null) {
                    return $this->mappingView($request, $columns, $action, $backUrl, $title, $request->input('token'), $path, [$column['key'] => __('Choose a column for :field.', ['field' => $column['label']])]);
                }
            }

            $full = Storage::disk('local')->path($path);
            $rows = CsvImporter::parseMapped($full, pathinfo($path, PATHINFO_EXTENSION), $mapping);
            Storage::disk('local')->delete($path);

            return $rows;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls']]);
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension() ?: 'csv');
        $extension = in_array($extension, ['csv', 'txt', 'xlsx', 'xls'], true) ? $extension : 'csv';

        $token = (string) Str::uuid().'.'.$extension;
        Storage::disk('local')->putFileAs($dir, $file, $token);
        $path = $dir.'/'.$token;
        $full = Storage::disk('local')->path($path);

        $headers = CsvImporter::headers($full, $extension);
        $guess = $this->guessColumnMapping($columns, $headers);
        $missingRequired = collect($columns)->contains(fn ($c) => $c['required'] && $guess[$c['key']] === null);

        if (! $missingRequired && ! $request->boolean('review_mapping')) {
            $rows = CsvImporter::parseMapped($full, $extension, $guess);
            Storage::disk('local')->delete($path);

            return $rows;
        }

        return $this->mappingView($request, $columns, $action, $backUrl, $title, $token, $path, [], $guess);
    }

    private function mappingView(Request $request, array $columns, string $action, string $backUrl, string $title, string $token, string $path, array $errors = [], ?array $guess = null)
    {
        $full = Storage::disk('local')->path($path);
        $headers = CsvImporter::headers($full, pathinfo($path, PATHINFO_EXTENSION));
        $guess ??= $this->guessColumnMapping($columns, $headers);
        $selected = $request->input('mapping', []);
        $raw = CsvImporter::readRaw($full, pathinfo($path, PATHINFO_EXTENSION));
        $sample = array_slice($raw, 1, 3);

        return response()->view('user.partials.import-mapping', [
            'mappingErrors' => array_values($errors),
            'columns' => $columns, 'headers' => $headers, 'guess' => $guess, 'selected' => $selected,
            'sample' => $sample, 'token' => $token, 'action' => $action, 'backUrl' => $backUrl, 'title' => $title,
        ]);
    }

    /**
     * Best-guess mapping of each target field to the index of a file column,
     * matching the field key, its (English or Arabic) label and a few common
     * aliases. Each file column is used at most once.
     *
     * @return array<string, int|null>
     */
    protected function guessColumnMapping(array $columns, array $headers): array
    {
        $aliases = [
            'name' => ['name', 'full_name', 'client_name', 'customer_name', 'supplier_name', 'item_name', 'product', 'product_name', 'description', 'الاسم', 'اسم', 'اسم العميل', 'اسم المورد', 'اسم الصنف', 'اسم المنتج'],
            'type' => ['type', 'client_type', 'نوع'],
            'item_type' => ['item_type', 'type', 'نوع الصنف'],
            'email' => ['email', 'e-mail', 'email_address', 'البريد', 'البريد الإلكتروني'],
            'phone' => ['phone', 'mobile', 'telephone', 'tel', 'phone_number', 'الجوال', 'الهاتف', 'رقم الجوال'],
            'vat_number' => ['vat_number', 'vat', 'vat_no', 'tax_number', 'tax_id', 'الرقم الضريبي'],
            'cr_number' => ['cr_number', 'cr', 'cr_no', 'commercial_register', 'السجل التجاري'],
            'city' => ['city', 'town', 'المدينة'],
            'notes' => ['notes', 'note', 'remarks', 'comments', 'ملاحظات'],
            'sku' => ['sku', 'item_code', 'code', 'product_code', 'الكود', 'رمز الصنف'],
            'barcode' => ['barcode', 'bar_code', 'ean', 'upc', 'الباركود'],
            'category' => ['category', 'group', 'التصنيف', 'الفئة'],
            'unit_price' => ['unit_price', 'sale_price', 'selling_price', 'price', 'سعر البيع', 'السعر'],
            'purchase_price' => ['purchase_price', 'cost', 'cost_price', 'buying_price', 'سعر الشراء', 'التكلفة'],
            'vat_rate' => ['vat_rate', 'tax_rate', 'vat_%', 'vat%', 'نسبة الضريبة'],
        ];

        $norm = fn (string $v) => mb_strtolower(trim(preg_replace('/[\s\-]+/', '_', $v)));
        $normalizedHeaders = array_map($norm, $headers);
        $used = [];
        $result = [];

        foreach ($columns as $column) {
            $candidates = array_map($norm, array_merge([$column['key'], $column['label']], $aliases[$column['key']] ?? []));
            $result[$column['key']] = null;

            foreach ($normalizedHeaders as $index => $header) {
                if ($header !== '' && ! in_array($index, $used, true) && in_array($header, $candidates, true)) {
                    $result[$column['key']] = $index;
                    $used[] = $index;
                    break;
                }
            }
        }

        return $result;
    }
}
