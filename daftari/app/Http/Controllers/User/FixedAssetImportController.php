<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Services\Accounting\LedgerPostingService;
use App\Support\CsvImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Brings an existing fixed-asset register in from a CSV. Each asset is loaded as
 * an OPENING position as of `as_of_date`: one journal debits Fixed Assets for the
 * cost, credits Accumulated Depreciation for what was already depreciated, and
 * plugs the difference into Owner's Equity — exactly like the opening-balances
 * screen, so don't also load the same assets through that screen or a manual
 * journal. Depreciation then resumes the month after as_of_date; nothing before
 * it is re-posted. Bad rows are skipped and reported, the rest still import.
 */
class FixedAssetImportController extends Controller
{
    public function show()
    {
        return view('user.fixed-assets.import');
    }

    public function template()
    {
        $csv = "name,acquisition_date,acquisition_cost,useful_life_years,salvage_value,depreciation_method,accumulated_depreciation,as_of_date,serial_number,category,branch,notes\n"
            ."Delivery van,2023-03-01,60000,5,5000,straight_line,24000,2026-12-31,VAN-123,Vehicles,,\n"
            ."Office laptop,2025-06-15,4500,3,0,straight_line,1100,2026-12-31,,,,\n";

        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="fixed-assets-template.csv"']);
    }

    public function import(Request $request, LedgerPostingService $ledger)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt']]);

        $company = Auth::user()->company;
        $assetAccount = AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT');
        $accumAccount = AccountMapping::resolve($company->id, 'ACCUMULATED_DEPRECIATION_DEFAULT');
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->where('is_active', true)->first();

        if (! $assetAccount || ! $accumAccount || ! $equity) {
            return redirect()->route('app.fixed-assets.import')->withErrors(['file' => __('Set the Fixed assets and Accumulated depreciation account mappings (and keep Owner\'s Equity 3000 active) before importing.')]);
        }

        $categories = FixedAssetCategory::where('company_id', $company->id)->get()->keyBy(fn ($c) => mb_strtolower(trim($c->name)));
        $branches = Branch::where('company_id', $company->id)->get()->keyBy(fn ($b) => mb_strtolower(trim($b->name)));
        $imported = 0;
        $total = 0;
        $errors = [];

        foreach (CsvImporter::parse($request->file('file')) as $index => $row) {
            $total++;
            $line = $index + 2;

            try {
                $data = $this->buildRow($row, $line, $categories, $branches);

                if (FixedAsset::where('company_id', $company->id)->where('name', $data['name'])->whereDate('acquisition_date', $data['acquisition_date'])
                    ->where('acquisition_cost', $data['acquisition_cost'])->where('serial_number', $data['serial_number'])->exists()) {
                    throw new InvalidArgumentException(__('already imported (same name, date, cost and serial number).'));
                }

                DB::transaction(function () use ($company, $data, $ledger, $assetAccount, $accumAccount, $equity) {
                    $asOf = Carbon::parse($data['as_of_date']);
                    $accum = $data['accumulated_depreciation'];
                    $asset = FixedAsset::create(array_merge(Arr::except($data, ['as_of_date']), [
                        'company_id' => $company->id, 'created_by' => Auth::id(), 'account_id' => $assetAccount->id,
                        'depreciation_opening_date' => $accum > 0 ? $asOf : null, 'status' => 'active',
                    ]));

                    $lines = [['account_id' => $assetAccount->id, 'debit' => $data['acquisition_cost']]];
                    if ($accum > 0) {
                        $lines[] = ['account_id' => $accumAccount->id, 'credit' => $accum];
                    }
                    $lines[] = ['account_id' => $equity->id, 'credit' => round($data['acquisition_cost'] - $accum, 2)];

                    $ledger->post($company, 'fixed_asset_opening', $asset->id, __('Opening position — :name (:code)', ['name' => $asset->name, 'code' => $asset->asset_code]), $asOf, $lines);
                });
                $imported++;
            } catch (PeriodLockedException|InvalidArgumentException $e) {
                $errors[] = __('Row :line: :error', ['line' => $line, 'error' => $e->getMessage()]);
            }
        }

        AuditLog::record('fixed_asset.import', null, __(':count fixed asset(s) imported via CSV', ['count' => $imported]));

        return redirect()->route('app.fixed-assets.import')->with('import_result', [
            'imported' => $imported, 'total' => $total, 'errors' => $errors, 'label' => __('asset(s)'),
        ]);
    }

    private function buildRow(array $row, int $line, $categories, $branches): array
    {
        $name = trim($row['name'] ?? '');
        if ($name === '') {
            throw new InvalidArgumentException(__('no name.'));
        }

        try {
            $acquired = Carbon::parse($row['acquisition_date'] ?? '')->toDateString();
            $asOf = Carbon::parse($row['as_of_date'] ?? '')->toDateString();
        } catch (\Throwable) {
            throw new InvalidArgumentException(__('acquisition_date and as_of_date must be valid dates (YYYY-MM-DD).'));
        }
        if ($acquired > $asOf) {
            throw new InvalidArgumentException(__('the acquisition date is after the as-of date.'));
        }

        $cost = $this->number($row['acquisition_cost'] ?? '');
        $salvage = $this->number($row['salvage_value'] ?? '');
        $accum = $this->number($row['accumulated_depreciation'] ?? '');
        if ($cost === null || $cost <= 0) {
            throw new InvalidArgumentException(__('acquisition_cost must be a number above zero.'));
        }
        $salvage ??= 0.0;
        $accum ??= 0.0;
        if ($salvage < 0 || $salvage > $cost) {
            throw new InvalidArgumentException(__('salvage_value must be between zero and the cost.'));
        }
        if ($accum < 0 || $accum > round($cost - $salvage, 2)) {
            throw new InvalidArgumentException(__('accumulated_depreciation cannot be negative or exceed cost minus salvage value.'));
        }

        $life = (int) ($row['useful_life_years'] ?? 0);
        if ($life < 1 || $life > 100) {
            throw new InvalidArgumentException(__('useful_life_years must be between 1 and 100.'));
        }

        $method = trim($row['depreciation_method'] ?? '') ?: 'straight_line';
        if (! in_array($method, FixedAsset::DEPRECIATION_METHODS, true)) {
            throw new InvalidArgumentException(__('depreciation_method must be one of: :list.', ['list' => implode(', ', FixedAsset::DEPRECIATION_METHODS)]));
        }

        $categoryName = mb_strtolower(trim($row['category'] ?? ''));
        $category = $categoryName !== '' ? $categories->get($categoryName) : null;
        if ($categoryName !== '' && ! $category) {
            throw new InvalidArgumentException(__('category ":name" was not found (create it first or leave it blank).', ['name' => $row['category']]));
        }

        $branchName = mb_strtolower(trim($row['branch'] ?? ''));
        $branch = $branchName !== '' ? $branches->get($branchName) : null;
        if ($branchName !== '' && ! $branch) {
            throw new InvalidArgumentException(__('branch ":name" was not found.', ['name' => $row['branch']]));
        }

        return [
            'name' => $name, 'serial_number' => trim($row['serial_number'] ?? '') ?: null, 'acquisition_date' => $acquired, 'as_of_date' => $asOf,
            'acquisition_cost' => $cost, 'salvage_value' => $salvage, 'useful_life_years' => $life, 'depreciation_method' => $method,
            'accumulated_depreciation' => $accum, 'fixed_asset_category_id' => $category?->id, 'branch_id' => $branch?->id,
            'notes' => trim($row['notes'] ?? '') ?: null,
        ];
    }

    private function number(string $value): ?float
    {
        $value = str_replace(',', '', trim($value));

        return $value === '' ? null : (is_numeric($value) ? round((float) $value, 2) : null);
    }
}
