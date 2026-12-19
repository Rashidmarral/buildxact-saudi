<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ImportsCsv;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountMappingBranchOverride;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\JournalEntryLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    use ExportsCsv, ImportsCsv;

    private const TYPES = ['asset', 'liability', 'equity', 'revenue', 'expense'];

    /**
     * "Update the account types to include: Current Asset, Fixed Asset,
     * Contra-Asset, Current Liability, Long-Term Liability, COGS,
     * Operating Expense, and Other Income" — these are categories, not
     * the broader asset/liability/equity/revenue/expense `type` column
     * (which drives normal_balance/financial-statement-section
     * semantics and stays as-is): all but Contra-Asset already exist as
     * real seeded categories (Account::categoryForCode()) under
     * different but equivalent names ("Current Assets", "Fixed Assets",
     * "Current Liabilities", "Non-current Liabilities", "Cost of Goods
     * Sold", "Operating Expenses", "Other Income"). Contra-Asset itself
     * was never a category anywhere — Accumulated Depreciation shares
     * the plain "Fixed Assets" category with Fixed Assets itself — only
     * the type+normal_balance combination (type 'asset', normal_balance
     * 'credit') actually made it behave as a contra account, with
     * nothing in the Chart of Accounts UI surfacing that combination as
     * a real, nameable concept. Suggested here (merged with whatever a
     * company's own chart already uses — see $existingCategories below)
     * so creating a custom contra-asset account (e.g. "Allowance for
     * Doubtful Accounts") is discoverable rather than something only
     * works if you already know to flip normal_balance by hand.
     *
     * Matched to the exact category strings Account::categoryForCode()
     * already seeds (plural "Current Assets" not "Current Asset",
     * "Non-current Liabilities" for what the request called "Long-Term
     * Liability", "Cost of Goods Sold" for "COGS", ...) rather than the
     * request's own wording verbatim — picking the request's literal
     * singular/abbreviated form here would silently create a second,
     * near-identical category next to the one every seeded account
     * already uses, fragmenting the grouped Trial Balance/Balance Sheet
     * instead of filing a custom account under the same bucket.
     */
    private const SUGGESTED_CATEGORIES = [
        'Current Assets', 'Fixed Assets', 'Contra-Asset',
        'Current Liabilities', 'Non-current Liabilities',
        'Cost of Goods Sold', 'Operating Expenses', 'Other Income',
    ];

    /**
     * "Re-export the general ledger... plus the chart of accounts"
     * (external accounts review, EX-16/Close action #2) — the Chart of
     * Accounts page had no export at all, only the on-screen list,
     * which an external reviewer can't easily work with. Respects
     * whatever search/type/show_inactive filter is currently applied,
     * same as every other list export in this app.
     */
    public function exportCsv(Request $request)
    {
        $company = Auth::user()->company;

        $accounts = $company->accounts()
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q2) => $q2
                ->where('name', 'like', '%'.$request->query('search').'%')
                ->orWhere('name_ar', 'like', '%'.$request->query('search').'%')
                ->orWhere('code', 'like', '%'.$request->query('search').'%')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->when(! $request->boolean('show_inactive'), fn ($q) => $q->where('is_active', true))
            ->orderBy('code')
            ->get();

        $balancesByAccountId = JournalEntryLine::whereIn('account_id', $accounts->pluck('id'))
            ->selectRaw('account_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');

        return $this->csvResponse('chart-of-accounts.csv',
            [__('Code'), __('Name'), __('Name (Arabic)'), __('Type'), __('Category'), __('Normal balance'), __('Status'), __('Balance')],
            $accounts->map(function (Account $account) use ($balancesByAccountId) {
                $totals = $balancesByAccountId->get($account->id);
                $debit = (float) ($totals->total_debit ?? 0);
                $credit = (float) ($totals->total_credit ?? 0);
                $balance = $account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit;

                return [
                    $account->code, $account->name, $account->name_ar, $account->type, $account->category,
                    $account->normal_balance, $account->is_active ? __('Active') : __('Inactive'),
                    number_format($balance, 2, '.', ''),
                ];
            }));
    }

    public function showImport()
    {
        return view('user.accounts.import');
    }

    public function importTemplate()
    {
        $csv = "code,name,name_ar,type,normal_balance,category,parent_code\n"
            .'"2000-010","Al Noor Trading (supplier)","النور للتجارة",liability,credit,"Accounts Payable",2000'."\n"
            .'"5400","Office Supplies","مستلزمات مكتبية",expense,,"Operating Expenses",'."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="chart-of-accounts-template.csv"',
        ]);
    }

    /**
     * Bulk-load a chart of accounts. Row by row, like every other importer
     * here: a bad row (duplicate code, unknown type, missing parent) is
     * skipped and reported, the rest still import. A parent_code must
     * already exist — either in the company's chart or earlier in the file.
     * normal_balance is optional and defaults to the type's natural side.
     */
    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt']]);

        $companyId = Auth::user()->company_id;

        $result = $this->runCsvImport(
            $request->file('file'),
            function (array $row) use ($companyId) {
                $type = strtolower($row['type'] ?? '');
                $data = Validator::make([
                    'code' => $row['code'] ?? null,
                    'name' => ($row['name'] ?? '') ?: null,
                    'name_ar' => ($row['name_ar'] ?? '') ?: null,
                    'type' => $type,
                    'normal_balance' => strtolower($row['normal_balance'] ?? '') ?: Account::naturalNormalBalanceForType($type),
                    'category' => ($row['category'] ?? '') ?: null,
                    'parent_code' => ($row['parent_code'] ?? '') ?: null,
                ], [
                    'code' => ['required', 'string', 'max:20', Rule::unique('accounts', 'code')->where('company_id', $companyId)],
                    'name' => ['required', 'string', 'max:255'],
                    'name_ar' => ['nullable', 'string', 'max:255'],
                    'type' => ['required', Rule::in(self::TYPES)],
                    'normal_balance' => ['required', 'in:debit,credit'],
                    'category' => ['nullable', 'string', 'max:255'],
                    'parent_code' => ['nullable', 'string', Rule::exists('accounts', 'code')->where('company_id', $companyId)],
                ], [
                    'code.unique' => __('Account code :code already exists.', ['code' => $row['code'] ?? '']),
                    'parent_code.exists' => __('Parent account :code was not found (it must exist already, or appear earlier in the file).', ['code' => $row['parent_code'] ?? '']),
                ])->validate();

                $data['parent_account_id'] = isset($data['parent_code'])
                    ? Account::where('company_id', $companyId)->where('code', $data['parent_code'])->value('id')
                    : null;
                unset($data['parent_code']);

                return $data;
            },
            fn (array $data) => Account::create($data + ['company_id' => $companyId])
        );

        AuditLog::record('account.import', null, __(':count account(s) imported via CSV', ['count' => $result['imported']]));

        return redirect()->route('app.accounts.import')->with('import_result', $result);
    }

    public function index(Request $request)
    {
        $company = Auth::user()->company;
        $view = $request->query('view', 'list') === 'tree' ? 'tree' : 'list';

        $accounts = $company->accounts()
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q2) => $q2
                ->where('name', 'like', '%'.$request->query('search').'%')
                ->orWhere('name_ar', 'like', '%'.$request->query('search').'%')
                ->orWhere('code', 'like', '%'.$request->query('search').'%')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->when(! $request->boolean('show_inactive'), fn ($q) => $q->where('is_active', true))
            ->orderBy('code')
            ->get();

        $mappings = $company->accountMappings()->with('account')->get()->keyBy('key');
        $activeAccounts = $company->accounts()->where('is_active', true)->orderBy('code')->get();

        // "No account balance or 'view ledger' link on the Chart of
        // Accounts list" — one grouped query for every account shown,
        // not one query per row (Account::currentBalance() exists for a
        // single account elsewhere, but calling it per row here would be
        // exactly the N+1 this audit is trying to get the app away from).
        $balancesByAccountId = JournalEntryLine::whereIn('account_id', $accounts->pluck('id'))
            ->selectRaw('account_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');

        $balances = $accounts->mapWithKeys(function (Account $account) use ($balancesByAccountId) {
            $totals = $balancesByAccountId->get($account->id);
            $debit = (float) ($totals->total_debit ?? 0);
            $credit = (float) ($totals->total_credit ?? 0);

            return [$account->id => $account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit];
        });

        return view('user.accounts.index', [
            'accounts' => $accounts,
            'balances' => $balances,
            'types' => self::TYPES,
            'mappings' => $mappings,
            'mappingCatalog' => AccountMapping::catalog(),
            'activeAccounts' => $activeAccounts,
            'branches' => $company->branches()->orderBy('name')->get(),
            'view' => $view,
            'allAccounts' => $company->accounts()->orderBy('code')->get(),
            // Lets a custom account be filed under an existing category
            // (so it shows up correctly on Trial Balance/Balance Sheet
            // instead of always landing in the generic "Other :type"
            // catch-all) without forcing a fixed, closed list — a
            // company's own chart can need a category Daftari never
            // seeded.
            'existingCategories' => $company->accounts()->whereNotNull('category')->distinct()->pluck('category')
                ->merge(self::SUGGESTED_CATEGORIES)->unique()->sort()->values(),
        ]);
    }

    /**
     * One branch's Sales/Purchases account overrides (see
     * AccountMapping::branchOverridableKeys()) — any key left unset here
     * falls back to the company-wide default shown on the main Accounts
     * page, exactly like Hamly's own per-location mapping screen.
     */
    public function branchMappings(Branch $branch)
    {
        $company = Auth::user()->company;
        abort_unless($branch->company_id === $company->id, 404);

        $overrides = $branch->accountMappingOverrides()->with('account')->get()->keyBy('key');
        $activeAccounts = $company->accounts()->where('is_active', true)->orderBy('code')->get();
        $catalog = AccountMapping::catalog();
        $overridableKeys = collect(AccountMapping::branchOverridableKeys())->mapWithKeys(fn ($key) => [$key => $catalog[$key]]);

        return view('user.accounts.branch-mappings', [
            'branch' => $branch,
            'overrides' => $overrides,
            'overridableKeys' => $overridableKeys,
            'activeAccounts' => $activeAccounts,
            'companyMappings' => $company->accountMappings()->with('account')->get()->keyBy('key'),
        ]);
    }

    public function updateBranchMapping(Request $request, Branch $branch): RedirectResponse
    {
        $company = Auth::user()->company;
        abort_unless($branch->company_id === $company->id, 404);

        $data = $request->validate([
            'key' => ['required', Rule::in(AccountMapping::branchOverridableKeys())],
            // Empty clears the override — "use the company default" is
            // itself a valid, common choice, not an error.
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $company->id)->where('is_active', true)],
        ]);

        if (empty($data['account_id'])) {
            $branch->accountMappingOverrides()->where('key', $data['key'])->delete();

            return back()->with('status', __('Now using the company default for this key.'));
        }

        $allowedType = AccountMapping::catalog()[$data['key']]['allowed_type'] ?? null;
        $account = Account::where('company_id', $company->id)->find($data['account_id']);

        if ($allowedType && $account && $account->type !== $allowedType) {
            return back()->withErrors(['account_id' => __('This role requires a(n) :type account — the selected account is a(n) :actual account.', ['type' => $allowedType, 'actual' => $account->type])]);
        }

        AccountMappingBranchOverride::updateOrCreate(
            ['company_id' => $company->id, 'branch_id' => $branch->id, 'key' => $data['key']],
            ['account_id' => $data['account_id']]
        );

        return back()->with('status', __('Branch override saved.'));
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('accounts')->where('company_id', $companyId)],
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'type' => ['required', Rule::in(self::TYPES)],
            'category' => ['nullable', 'string', 'max:255'],
            'parent_account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'normal_balance' => ['required', 'in:debit,credit'],
        ]);

        $account = Auth::user()->company->accounts()->create($data);

        AuditLog::record('account.create', $account, __('Created account :code — :name', ['code' => $account->code, 'name' => $account->name]));

        return back()->with('status', __('Account added.'));
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('accounts')->where('company_id', $companyId)->ignore($account->id)],
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'type' => ['required', Rule::in(self::TYPES)],
            'category' => ['nullable', 'string', 'max:255'],
            'parent_account_id' => [
                'nullable',
                Rule::exists('accounts', 'id')->where('company_id', $companyId),
                Rule::notIn([$account->id]),
            ],
            'normal_balance' => ['required', 'in:debit,credit'],
        ]);

        if ($account->is_system) {
            // System accounts keep their code/type/normal balance stable —
            // mappings and the posting engine rely on these being fixed —
            // only the display name and parent (for tree-view grouping)
            // are editable.
            $old = ['name' => $account->name, 'name_ar' => $account->name_ar, 'parent_account_id' => $account->parent_account_id];
            // name_ar/parent_account_id are both nullable, so $request->validate()
            // omits either key entirely when the request didn't send it at
            // all (as opposed to sending it blank) — direct array access
            // here threw an "Undefined array key" the moment that happened.
            $account->update(['name' => $data['name'], 'name_ar' => $data['name_ar'] ?? null, 'parent_account_id' => $data['parent_account_id'] ?? null]);

            AuditLog::record('account.update', $account, __('Updated account :code', ['code' => $account->code]), old: $old, new: $account->only(array_keys($old)));

            return back()->with('status', __('Account updated.'));
        }

        // Commercial audit finding A5: type and normal_balance drive the
        // sign and financial-statement section of every balance computed
        // from this account's journal entries (FinancialReportService —
        // Trial Balance, General Ledger, Balance Sheet, Income
        // Statement). Letting either change after real postings exist
        // silently rewrites how those historical transactions present
        // without touching a single journal entry — the same
        // "mirrors destroy()'s existing guards" reasoning deactivate()
        // and destroy() above already apply, extended to cover editing.
        // Only actually blocked if the admin tried to change one of
        // them — renaming, recategorizing, or reparenting an account
        // with real history stays unaffected.
        $changingClassification = $data['type'] !== $account->type || $data['normal_balance'] !== $account->normal_balance;

        if ($changingClassification && $account->journalEntryLines()->exists()) {
            return back()->withErrors(['account' => __('This account has journal entries posted to it — its type and normal balance cannot be changed. Other fields can still be edited.')])->withInput();
        }

        $old = $account->only(array_keys($data));
        $account->update($data);

        AuditLog::record('account.update', $account, __('Updated account :code — :name', ['code' => $account->code, 'name' => $account->name]), old: $old, new: $account->only(array_keys($data)));

        return back()->with('status', __('Account updated.'));
    }

    /**
     * Commercial audit finding A1: this used to unconditionally flip
     * is_active, contradicting the page's own copy ("System accounts and
     * required mappings cannot be deactivated once used") — nothing
     * actually enforced that. Deactivating a mapped or in-use account
     * doesn't stop new postings (AccountMapping::resolve() doesn't check
     * is_active), it just makes the account vanish from every report that
     * filters on is_active (Trial Balance, Balance Sheet, Income
     * Statement, Zakat) while the posting keeps accumulating there —
     * silently unbalancing what those reports show. Mirrors destroy()'s
     * existing guards.
     */
    public function deactivate(Account $account): RedirectResponse
    {
        if ($account->is_system) {
            return back()->withErrors(['account' => __('System accounts cannot be deactivated.')]);
        }

        if ($account->journalEntryLines()->exists()) {
            return back()->withErrors(['account' => __('This account has journal entries posted to it and cannot be deactivated. If its balance is zero use Retire; if it duplicates another account use Merge.')]);
        }

        if (Auth::user()->company->accountMappings()->where('account_id', $account->id)->exists()) {
            return back()->withErrors(['account' => __('This account is used in an account mapping. Repoint the mapping before deactivating it.')]);
        }

        // AccountMapping::resolve() already falls back to the company
        // default when a branch override's own account is inactive, so
        // this isn't unsafe the way a deactivated company-wide mapping
        // would be — but deactivating here still silently stops using
        // whatever branch the owner deliberately configured this account
        // for, with nothing on screen to explain why. Same friendly block
        // as the company-wide mapping case above, for the same reason:
        // repoint it on purpose instead of having it happen by accident.
        if (AccountMappingBranchOverride::where('account_id', $account->id)->exists()) {
            return back()->withErrors(['account' => __('This account is used as a branch account mapping override. Repoint that override before deactivating it.')]);
        }

        $account->update(['is_active' => false]);

        AuditLog::record('account.deactivate', $account, __('Deactivated account :code — :name', ['code' => $account->code, 'name' => $account->name]));

        return back()->with('status', __('Account deactivated.'));
    }

    public function activate(Account $account): RedirectResponse
    {
        if ($account->isRetiredOrMerged()) {
            return back()->withErrors(['account' => $account->status === Account::STATUS_MERGED
                ? __('This account was merged into another — reverse the merge (Chart of Accounts › Merge history) to restore it.')
                : __('This account is retired — use "Reactivate" on it instead.')]);
        }

        $account->update(['is_active' => true]);

        AuditLog::record('account.activate', $account, __('Activated account :code — :name', ['code' => $account->code, 'name' => $account->name]));

        return back()->with('status', __('Account activated.'));
    }

    public function destroy(Account $account): RedirectResponse
    {
        if ($account->is_system) {
            return back()->withErrors(['account' => __('System accounts cannot be deleted — deactivate it instead.')]);
        }

        if ($account->journalEntryLines()->exists()) {
            return back()->withErrors(['account' => __('This account has journal entries posted to it and cannot be deleted.')]);
        }

        if (Auth::user()->company->accountMappings()->where('account_id', $account->id)->exists()) {
            return back()->withErrors(['account' => __('This account is used in an account mapping. Repoint the mapping before deleting it.')]);
        }

        // account_mapping_branch_overrides.account_id is restrictOnDelete()
        // at the DB level, so an unchecked delete here was never actually
        // destructive — it just failed with the generic "still linked to
        // other records" exception-handler message instead of this
        // method's own specific, actionable one, the only "in use" case
        // this method didn't already give a friendly error for.
        if (AccountMappingBranchOverride::where('account_id', $account->id)->exists()) {
            return back()->withErrors(['account' => __('This account is used as a branch account mapping override. Repoint or remove that override before deleting it.')]);
        }

        $code = $account->code;
        $name = $account->name;
        $account->delete();

        // $account's own row is gone, so it can't be morphTo'd as the
        // log's subject — mirrors RecurringJournalEntryController's
        // delete() logging, which has the exact same constraint.
        AuditLog::record('account.delete', null, __('Deleted account :code — :name', ['code' => $code, 'name' => $name]));

        return back()->with('status', __('Account deleted.'));
    }

    public function updateMapping(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', Rule::in(array_keys(AccountMapping::catalog()))],
            // is_active is enforced here, not just by the <select> only
            // listing $activeAccounts in the view — a crafted POST could
            // otherwise point a mapping at an inactive account.
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', Auth::user()->company_id)->where('is_active', true)],
        ]);

        // Commercial audit finding A4: nothing previously stopped mapping
        // a semantic role to an account of the wrong type — e.g. VAT
        // Output (which the posting engine always credits as a liability)
        // pointed at an expense account — silently corrupting Trial
        // Balance, Balance Sheet, and every report built on account type.
        $allowedType = AccountMapping::catalog()[$data['key']]['allowed_type'] ?? null;
        $account = Account::where('company_id', Auth::user()->company_id)->find($data['account_id']);

        if ($allowedType && $account && $account->type !== $allowedType) {
            return back()->withErrors(['account_id' => __('This role requires a(n) :type account — the selected account is a(n) :actual account.', ['type' => $allowedType, 'actual' => $account->type])]);
        }

        // Repointing a mapping silently changes where every FUTURE
        // posting of that kind lands company-wide (e.g. every VAT Output
        // credit, every new bank account's parent) without touching a
        // single existing journal entry — exactly the kind of change a
        // later "why does this report look different" investigation
        // needs a record of, and nothing logged it before this.
        $previousAccount = Auth::user()->company->accountMappings()->where('key', $data['key'])->first()?->account;

        Auth::user()->company->accountMappings()->updateOrCreate(
            ['key' => $data['key']],
            ['account_id' => $data['account_id']]
        );

        $label = AccountMapping::catalog()[$data['key']]['label'] ?? $data['key'];
        AuditLog::record('account_mapping.update', null, __('Remapped :label from :old to :new', [
            'label' => $label,
            'old' => $previousAccount ? "{$previousAccount->code} — {$previousAccount->name}" : __('(none)'),
            'new' => "{$account->code} — {$account->name}",
        ]));

        return back()->with('status', __('Mapping saved.'));
    }
}
