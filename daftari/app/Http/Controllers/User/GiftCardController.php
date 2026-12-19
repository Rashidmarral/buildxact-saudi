<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\GiftCard;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Pos\GiftCardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

class GiftCardController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search'));

        $cards = GiftCard::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('code', 'like', '%'.$search.'%')->orWhere('holder_name', 'like', '%'.$search.'%')))
            ->orderByDesc('id')->paginate(25)->withQueryString();

        $outstanding = (float) GiftCard::where('status', 'active')->sum('balance');

        return view('user.gift-cards.index', compact('cards', 'search', 'outstanding'));
    }

    public function create()
    {
        return view('user.gift-cards.create', ['accounts' => $this->depositAccounts()]);
    }

    public function store(Request $request, GiftCardService $service, LedgerPostingService $ledger)
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:100000'],
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_personal', 0))],
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/'],
            'expires_at' => ['nullable', 'date', 'after:today'],
            'holder_name' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $card = DB::transaction(fn () => $service->issue(
                Auth::user()->company, (float) $data['amount'], BankAccount::findOrFail($data['bank_account_id']),
                $data['code'] ?? null, $data['expires_at'] ?? null, $data['holder_name'] ?? null, $data['notes'] ?? null, $ledger
            ));
        } catch (RuntimeException $e) {
            return back()->withErrors(['gift_card' => $e->getMessage()])->withInput();
        }

        AuditLog::record('gift_card.issue', $card, __('Sold gift card :code for :amount', ['code' => $card->code, 'amount' => number_format((float) $card->initial_amount, 2)]));

        return redirect()->route('app.gift-cards.show', $card)->with('status', __('Gift card sold. Give the customer the code below.'));
    }

    public function show(GiftCard $giftCard)
    {
        $giftCard->load('redemptions.sale');

        return view('user.gift-cards.show', ['card' => $giftCard]);
    }

    public function void(GiftCard $giftCard, GiftCardService $service, LedgerPostingService $ledger)
    {
        try {
            DB::transaction(fn () => $service->void($giftCard, $ledger));
        } catch (RuntimeException $e) {
            return back()->withErrors(['gift_card' => $e->getMessage()]);
        }

        AuditLog::record('gift_card.void', $giftCard, __('Cancelled gift card :code', ['code' => $giftCard->code]));

        return back()->with('status', __('Gift card cancelled and the sale reversed.'));
    }

    private function depositAccounts()
    {
        return BankAccount::where('is_active', true)->where('is_personal', false)->orderBy('name')->get();
    }
}
