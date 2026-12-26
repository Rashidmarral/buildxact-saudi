<?php

namespace App\Services\Pos;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\GiftCard;
use App\Models\GiftCardRedemption;
use App\Models\PaymentMode;
use App\Models\PosSale;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Prepaid gift cards. Selling one books the cash received as a liability
 * (Dr bank or cash, Cr Gift Card Liability) — nothing is revenue yet. A POS
 * sale paid by card debits that liability instead of cash, so revenue and VAT
 * are recognised at the till when the goods are handed over.
 */
class GiftCardService
{
    public const MODE_CODE = 'gift_card';

    public function liabilityAccount(Company $company): Account
    {
        $mapped = AccountMapping::resolve($company->id, 'GIFT_CARD_LIABILITY');

        if ($mapped) {
            return $mapped;
        }

        $account = Account::withoutGlobalScope('company')->where('company_id', $company->id)->where('name', 'Gift Card Liability')->first()
            ?? Account::create([
                'company_id' => $company->id,
                'code' => Account::nextAvailableCode($company->id, 2300, 2399) ?? (string) random_int(2400, 2499),
                'name' => 'Gift Card Liability',
                'name_ar' => 'التزامات بطاقات الهدايا',
                'type' => 'liability',
                'normal_balance' => 'credit',
                'is_active' => true,
            ]);

        AccountMapping::withoutGlobalScope('company')->updateOrCreate(['company_id' => $company->id, 'key' => 'GIFT_CARD_LIABILITY'], ['account_id' => $account->id]);

        return $account;
    }

    /** Makes "Gift card" a tender at the POS terminal, pointed at the liability account. */
    public function ensurePaymentMode(Company $company): PaymentMode
    {
        PaymentMode::seedDefaults($company->id);

        return PaymentMode::withoutGlobalScope('company')->updateOrCreate(
            ['company_id' => $company->id, 'code' => self::MODE_CODE],
            ['name' => __('Gift card'), 'name_ar' => 'بطاقة هدية', 'category' => 'other', 'linked_account_id' => $this->liabilityAccount($company)->id, 'is_active' => true, 'sort_order' => 5]
        );
    }

    public function issue(Company $company, float $amount, BankAccount $paidInto, ?string $code, ?string $expiresAt, ?string $holder, ?string $notes, LedgerPostingService $ledger): GiftCard
    {
        if ($amount <= 0) {
            throw new RuntimeException(__('The amount must be more than zero.'));
        }

        $code = $code ? Str::upper(trim($code)) : $this->newCode($company);

        if (GiftCard::where('code', $code)->exists()) {
            throw new RuntimeException(__('A gift card with that code already exists.'));
        }

        $this->ensurePaymentMode($company);

        $card = GiftCard::create([
            'company_id' => $company->id, 'code' => $code, 'initial_amount' => $amount, 'balance' => $amount, 'status' => 'active',
            'expires_at' => $expiresAt ?: null, 'holder_name' => $holder, 'notes' => $notes, 'issued_by' => Auth::id(),
        ]);

        $ledger->post($company, 'gift_card', $card->id, __('Gift card :code sold', ['code' => $card->code]), now(), [
            ['account_id' => $paidInto->glAccount()->id, 'debit' => $amount, 'memo' => $card->code],
            ['account_id' => $this->liabilityAccount($company)->id, 'credit' => $amount, 'memo' => $card->code],
        ]);

        return $card;
    }

    /** Takes $amount off the card for a POS sale. Call inside the sale's transaction. */
    public function redeem(Company $company, ?string $code, float $amount, PosSale $sale): void
    {
        $card = GiftCard::where('code', Str::upper(trim((string) $code)))->lockForUpdate()->first();

        if (! $card) {
            throw new RuntimeException(__('Gift card ":code" was not found.', ['code' => $code]));
        }

        if ($card->status === 'void') {
            throw new RuntimeException(__('Gift card :code has been cancelled.', ['code' => $card->code]));
        }

        if ($card->isExpired()) {
            throw new RuntimeException(__('Gift card :code expired on :date.', ['code' => $card->code, 'date' => $card->expires_at->format('d M Y')]));
        }

        if ((float) $card->balance + 0.001 < $amount) {
            throw new RuntimeException(__('Gift card :code has only :balance left.', ['code' => $card->code, 'balance' => number_format((float) $card->balance, 2)]));
        }

        $balance = round((float) $card->balance - $amount, 2);
        $card->update(['balance' => $balance, 'status' => $balance <= 0 ? 'used' : 'active']);

        GiftCardRedemption::create(['company_id' => $company->id, 'gift_card_id' => $card->id, 'pos_sale_id' => $sale->id, 'amount' => $amount]);
    }

    /** A voided sale hands its gift card value back. */
    public function restoreForSale(PosSale $sale): void
    {
        $redemptions = GiftCardRedemption::where('pos_sale_id', $sale->id)->whereNull('reverted_at')->with('card')->get();

        foreach ($redemptions as $redemption) {
            $card = $redemption->card;

            if ($card && $card->status !== 'void') {
                $card->update(['balance' => round((float) $card->balance + (float) $redemption->amount, 2), 'status' => 'active']);
            }

            $redemption->update(['reverted_at' => now()]);
        }
    }

    public function void(GiftCard $card, LedgerPostingService $ledger): void
    {
        if ($card->status === 'void') {
            throw new RuntimeException(__('This gift card is already cancelled.'));
        }

        if ($card->redemptions()->whereNull('reverted_at')->exists() || (float) $card->balance < (float) $card->initial_amount) {
            throw new RuntimeException(__('This card has already been used, so it cannot be cancelled.'));
        }

        $ledger->reverse($card->company, 'gift_card', $card->id, __('Gift card :code cancelled', ['code' => $card->code]));
        $card->update(['status' => 'void', 'balance' => 0]);
    }

    private function newCode(Company $company): string
    {
        do {
            $code = Str::upper(Str::random(4).'-'.Str::random(4).'-'.Str::random(4));
        } while (GiftCard::where('code', $code)->exists());

        return $code;
    }
}
