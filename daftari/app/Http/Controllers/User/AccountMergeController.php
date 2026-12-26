<?php

namespace App\Http\Controllers\User;

use App\Exceptions\AccountRetirementException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountMerge;
use App\Services\Accounting\AccountRetirementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Account Merge & Retirement screens: preview + confirm a merge, retire a
 * zero-balance account, reactivate a retired one, and review/reverse merges.
 */
class AccountMergeController extends Controller
{
    public function __construct(private AccountRetirementService $service) {}

    public function create(Request $request)
    {
        $company = Auth::user()->company;
        $sourceIds = array_filter((array) $request->query('sources', []));
        $targetId = $request->integer('target') ?: null;
        $preview = ($sourceIds || $targetId) ? $this->service->previewMerge($company, $sourceIds, $targetId) : null;

        return view('user.accounts.merge', [
            'accounts' => $company->accounts()->where('is_active', true)->orderBy('code')->get(),
            'selectedSources' => array_map('intval', $sourceIds),
            'targetId' => $targetId,
            'reason' => (string) $request->query('reason', ''),
            'preview' => $preview,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sources' => ['required', 'array', 'min:1'],
            'sources.*' => ['integer'],
            'target' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $merge = $this->service->merge(Auth::user()->company, $data['sources'], (int) $data['target'], $data['reason']);
        } catch (AccountRetirementException|\InvalidArgumentException $e) {
            return redirect()->route('app.accounts.merge.create', ['sources' => $data['sources'], 'target' => $data['target'], 'reason' => $data['reason']])
                ->withErrors(['merge' => $e->getMessage()]);
        }

        return redirect()->route('app.accounts.merges.index')->with('status', __('Accounts merged. The reclass journal is posted and the old account is retired.'));
    }

    public function retire(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $this->service->retire(Auth::user()->company, [$account->id], $data['reason']);
        } catch (AccountRetirementException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }

        return back()->with('status', __('Account retired. It stays in history and reports but can no longer be used.'));
    }

    public function reactivate(Account $account): RedirectResponse
    {
        try {
            $this->service->reactivate($account);
        } catch (AccountRetirementException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }

        return back()->with('status', __('Account reactivated.'));
    }

    public function index()
    {
        return view('user.accounts.merges', [
            'merges' => AccountMerge::with('target', 'sources.account', 'journalEntry', 'reversalJournalEntry', 'creator')->latest('id')->paginate(25),
        ]);
    }

    public function reverse(Request $request, AccountMerge $merge): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $this->service->reverseMerge($merge, $data['reason']);
        } catch (AccountRetirementException|\InvalidArgumentException $e) {
            return back()->withErrors(['merge' => $e->getMessage()]);
        }

        return back()->with('status', __('Merge reversed by a compensating journal. The original accounts are active again.'));
    }
}
