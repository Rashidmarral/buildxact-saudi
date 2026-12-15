<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BillItem;
use App\Models\Branch;
use App\Models\FixedAssetTransfer;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\JournalEntry;
use App\Services\Accounting\AssetDepreciationService;
use App\Services\Accounting\FixedAssetLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FixedAssetController extends Controller
{
    use EnforcesStorageQuota, ResolvesPerPage;

    public function index(Request $request)
    {
        $assets = \App\Support\ListSearch::apply(FixedAsset::with('fixedAssetCategory')->orderBy('status')->orderByDesc('acquisition_date'), $request->query('search'), ['name', 'serial_number', 'notes'])->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.fixed-assets.index', compact('assets'));
    }

    /**
     * "i have create a bill for fixed asset but that fixed asset not
     * showing into my asset show page" — ?bill_item_id= (from the "Register
     * as Fixed Asset" link on a Bill's own show page) prefills the asset
     * from a Bill line already coded to a Fixed Assets account, so
     * registering it here never posts a second acquisition entry.
     */
    public function create(Request $request)
    {
        $company = Auth::user()->company;

        // Guarantees the three depreciation-related system accounts (and
        // their mappings) exist even for a company created before this
        // feature shipped — new companies already get them for free via
        // Account::seedSystemAccounts() at signup.
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        FixedAssetCategory::seedDefaults($company->id);

        $asset = new FixedAsset(['acquisition_date' => now()->toDateString(), 'useful_life_years' => 5]);

        if ($request->filled('bill_item_id')) {
            $billItem = BillItem::whereHas('bill', fn ($q) => $q->where('company_id', $company->id))
                ->whereDoesntHave('fixedAsset')
                ->with('bill')
                ->find($request->integer('bill_item_id'));

            if ($billItem) {
                $asset->fill([
                    'name' => $billItem->description,
                    'account_id' => $billItem->account_id,
                    'acquisition_date' => $billItem->bill->bill_date->toDateString(),
                    'acquisition_cost' => round((float) $billItem->quantity * (float) $billItem->unit_price, 2),
                    'linked_bill_item_id' => $billItem->id,
                ]);
            }
        }

        return view('user.fixed-assets.form', [
            'asset' => $asset,
            'glAccounts' => $this->fixedAssetGlAccountOptions(),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'categories' => FixedAssetCategory::where('is_active', true)->orderBy('name')->get(),
            'branches' => Branch::orderBy('name')->get(),
        ]);
    }

    /**
     * "why i can't select system accounts like on creating asset it
     * shows the account that i will create not from the system
     * account" — this field used to list every active account in the
     * company regardless of type (liabilities, revenue, expense, equity
     * all mixed in with the real asset accounts), so the system's own
     * seeded "1500 — Fixed Assets" account was buried in a long,
     * irrelevant list instead of standing out as the obvious default.
     * Scoped to asset-type, non-contra accounts only — a fixed asset is
     * never capitalized against a liability or an expense account, and
     * Accumulated Depreciation (is_contra) is the wrong direction to
     * capitalize into even though it shares the same "Fixed Assets"
     * category.
     */
    private function fixedAssetGlAccountOptions()
    {
        return Account::where('is_active', true)
            ->where('type', 'asset')
            ->where('is_contra', false)
            ->orderBy('code')
            ->get();
    }

    public function store(Request $request, FixedAssetLifecycleService $lifecycle)
    {
        $data = $this->validated($request);
        $company = Auth::user()->company;

        if (! empty($data['linked_bill_item_id'])) {
            $eligible = BillItem::whereHas('bill', fn ($q) => $q->where('company_id', $company->id))
                ->whereDoesntHave('fixedAsset')
                ->where('id', $data['linked_bill_item_id'])
                ->exists();

            if (! $eligible) {
                return back()->withErrors(['linked_bill_item_id' => __('This bill line is no longer available to link — it may already be registered as a fixed asset.')])->withInput();
            }

            // The form hides this field once linked (nothing it's set to
            // is ever read — acquire() skips posting an acquisition entry
            // entirely here), but a stray value from a stale page still
            // shouldn't end up stored as if it meant something.
            $data['bank_account_id'] = null;
        }

        $data['company_id'] = $company->id;
        $data['created_by'] = Auth::id();

        $asset = $lifecycle->acquire($company, $data);

        AuditLog::record('fixed_asset.create', $asset, __('Registered fixed asset :code', ['code' => $asset->asset_code]));

        return redirect()->route('app.fixed-assets.show', $asset)->with('status', __('Fixed asset registered.'));
    }

    public function edit(FixedAsset $fixedAsset)
    {
        return view('user.fixed-assets.form', [
            'asset' => $fixedAsset,
            'glAccounts' => $this->fixedAssetGlAccountOptions(),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            // A category this asset already uses stays offered even if it
            // was deactivated since — otherwise saving the form with no
            // other change would silently clear it.
            'categories' => FixedAssetCategory::where(fn ($q) => $q->where('is_active', true)->orWhere('id', $fixedAsset->fixed_asset_category_id))->orderBy('name')->get(),
            'branches' => Branch::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, FixedAsset $fixedAsset, FixedAssetLifecycleService $lifecycle)
    {
        $data = $this->validated($request);

        $error = $lifecycle->amend($fixedAsset, $data);

        if ($error) {
            return back()->withErrors(['asset' => $error]);
        }

        AuditLog::record('fixed_asset.update', $fixedAsset, __('Updated fixed asset :code', ['code' => $fixedAsset->asset_code]));

        return redirect()->route('app.fixed-assets.show', $fixedAsset)->with('status', __('Fixed asset updated.'));
    }

    public function show(FixedAsset $fixedAsset)
    {
        $fixedAsset->load('fixedAssetCategory', 'branch', 'attachments', 'transfers.fromBranch', 'transfers.toBranch');

        $depreciationEntries = JournalEntry::where('company_id', $fixedAsset->company_id)
            ->where('source_type', 'fixed_asset_depreciation')
            ->whereBetween('source_id', [$fixedAsset->id * 1_000_000, ($fixedAsset->id + 1) * 1_000_000 - 1])
            ->orderByDesc('entry_date')
            ->get();

        return view('user.fixed-assets.show', ['asset' => $fixedAsset, 'depreciationEntries' => $depreciationEntries, 'branches' => Branch::orderBy('name')->get()]);
    }

    public function runDepreciation(AssetDepreciationService $service)
    {
        $count = $service->postCatchUpForCompany(Auth::user()->company);

        return back()->with('status', $count > 0
            ? __(':count depreciation entries posted.', ['count' => $count])
            : __('No depreciation was due — every active asset is already fully caught up.'));
    }

    public function dispose(Request $request, FixedAsset $fixedAsset, FixedAssetLifecycleService $lifecycle)
    {
        abort_unless($fixedAsset->status === 'active', 404);

        $data = $request->validate([
            'disposed_at' => ['required', 'date'],
            'disposal_proceeds' => ['nullable', 'numeric', 'min:0'],
        ]);

        $error = $lifecycle->dispose($fixedAsset, (float) ($data['disposal_proceeds'] ?? 0), new \DateTime($data['disposed_at']));

        if ($error) {
            return back()->withErrors(['disposal' => $error]);
        }

        AuditLog::record('fixed_asset.dispose', $fixedAsset, __('Disposed fixed asset :code', ['code' => $fixedAsset->asset_code]));

        return redirect()->route('app.fixed-assets.show', $fixedAsset)->with('status', __('Asset marked as disposed.'));
    }

    /**
     * Moves an asset to another branch and keeps the history. It changes which
     * branch the asset belongs to (register, filters, labels); journals already
     * posted — and the depreciation still to post — are not re-allocated.
     */
    public function transfer(Request $request, FixedAsset $fixedAsset)
    {
        abort_unless($fixedAsset->status === 'active', 404);

        $companyId = Auth::user()->company_id;
        $data = $request->validate([
            'to_branch_id' => ['required', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'transferred_at' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        if ((int) $data['to_branch_id'] === (int) $fixedAsset->branch_id) {
            return back()->withErrors(['transfer' => __('The asset is already in that branch.')])->withInput();
        }

        $from = $fixedAsset->branch_id;
        DB::transaction(function () use ($fixedAsset, $data, $from) {
            FixedAssetTransfer::create([
                'company_id' => $fixedAsset->company_id, 'fixed_asset_id' => $fixedAsset->id, 'from_branch_id' => $from,
                'to_branch_id' => $data['to_branch_id'], 'transferred_at' => $data['transferred_at'], 'reason' => $data['reason'] ?? null, 'created_by' => Auth::id(),
            ]);
            $fixedAsset->update(['branch_id' => $data['to_branch_id']]);
        });

        AuditLog::record('fixed_asset.transfer', $fixedAsset, __('Transferred fixed asset :code to another branch', ['code' => $fixedAsset->asset_code]));

        return redirect()->route('app.fixed-assets.show', $fixedAsset)->with('status', __('Asset transferred.'));
    }

    public function impair(Request $request, FixedAsset $fixedAsset, FixedAssetLifecycleService $lifecycle)
    {
        abort_unless($fixedAsset->status === 'active', 404);

        $data = $request->validate([
            'impairment_amount' => ['required', 'numeric', 'min:0.01'],
            'impairment_date' => ['required', 'date'],
            'impairment_reason' => ['required', 'string', 'max:200'],
            'loss_account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', Auth::user()->company_id)->where('type', 'expense')],
        ]);

        $error = $lifecycle->impair($fixedAsset, (float) $data['impairment_amount'], new \DateTime($data['impairment_date']), $data['loss_account_id'] ?? null, $data['impairment_reason']);

        if ($error) {
            return back()->withErrors(['impairment' => $error])->withInput();
        }

        AuditLog::record('fixed_asset.impair', $fixedAsset, __('Impaired fixed asset :code by :amount', ['code' => $fixedAsset->asset_code, 'amount' => number_format((float) $data['impairment_amount'], 2)]));

        return redirect()->route('app.fixed-assets.show', $fixedAsset)->with('status', __('Asset written down.'));
    }

    public function undispose(FixedAsset $fixedAsset, FixedAssetLifecycleService $lifecycle)
    {
        abort_unless($fixedAsset->status === 'disposed', 404);

        $error = $lifecycle->undispose($fixedAsset);

        if ($error) {
            return back()->withErrors(['disposal' => $error]);
        }

        AuditLog::record('fixed_asset.undispose', $fixedAsset, __('Undid the disposal of fixed asset :code', ['code' => $fixedAsset->asset_code]));

        return redirect()->route('app.fixed-assets.show', $fixedAsset)->with('status', __('Disposal undone — the asset is active again.'));
    }

    public function storeAttachment(Request $request, FixedAsset $fixedAsset)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached($fixedAsset->company)) {
            return $rejected;
        }

        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240']]);

        $file = $request->file('file');

        $fixedAsset->attachments()->create([
            'company_id' => $fixedAsset->company_id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $file->store('fixed-asset-attachments', 'public'),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ]);

        return back()->with('status', __('File attached.'));
    }

    public function destroyAttachment(FixedAsset $fixedAsset, Attachment $attachment)
    {
        abort_unless($attachment->attachable_type === FixedAsset::class && $attachment->attachable_id === $fixedAsset->id, 404);

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Attachment removed.'));
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'fixed_asset_category_id' => ['nullable', Rule::exists('fixed_asset_categories', 'id')->where('company_id', $companyId)],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'acquisition_date' => ['required', 'date'],
            'acquisition_cost' => ['required', 'numeric', 'min:0.01'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'useful_life_years' => ['required', 'integer', 'min:1', 'max:100'],
            'depreciation_method' => ['nullable', Rule::in(FixedAsset::DEPRECIATION_METHODS)],
            'notes' => ['nullable', 'string', 'max:1000'],
            // Never trusted at face value — only ever a hidden field this
            // controller itself wrote onto the create() form; re-verified
            // against this company and re-checked for "not already
            // claimed by another asset" in store() below, exactly like
            // VatReturnPeriodController::linkPayment() re-verifies its own
            // candidate list rather than trusting the posted id.
            'linked_bill_item_id' => ['nullable', 'integer'],
        ]);

        // A left-blank field reaches here as an explicit null (Laravel's
        // ConvertEmptyStringsToNull), which the fixed_assets table's own
        // decimal(...)->default(0) column rejects outright — a DEFAULT
        // only applies when the column is omitted from the insert, not
        // when it's present with a NULL value.
        $data['salvage_value'] = $data['salvage_value'] ?? 0;
        // depreciation_method is nullable, so $request->validate() omits
        // the key entirely when the request didn't send it at all (as
        // opposed to sending it blank) — direct array access on a
        // missing key throws, same lesson as AccountController::update().
        $data['depreciation_method'] = ($data['depreciation_method'] ?? '') ?: 'straight_line';

        return $data;
    }
}
