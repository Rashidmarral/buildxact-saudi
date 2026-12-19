<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\Request;

/**
 * One register for every cheque taken (receipt vouchers) and written
 * (payment vouchers): what is still outstanding, what falls due, what has
 * cleared, what bounced. Clearing reuses the vouchers' own action so the
 * ledger entries are identical; a bounce voids the voucher (restoring the
 * invoice / bill balance) and records the date.
 */
class ChequeRegisterController extends Controller
{
    public function index(Request $request)
    {
        $direction = in_array($request->query('direction'), ['in', 'out'], true) ? $request->query('direction') : 'all';
        $status = in_array($request->query('status'), ['outstanding', 'due', 'cleared', 'bounced', 'all'], true) ? $request->query('status') : 'outstanding';
        $q = trim((string) $request->query('q', ''));

        $rows = collect();

        foreach (['in' => ReceiptVoucher::class, 'out' => PaymentVoucher::class] as $dir => $model) {
            if ($direction !== 'all' && $direction !== $dir) {
                continue;
            }

            $query = $model::query()->where('method', 'cheque')->with(['client', 'supplier', 'bankAccount']);

            $query->where(function ($w) use ($status) {
                $today = now()->toDateString();
                match ($status) {
                    'outstanding' => $w->where('status', 'issued')->whereNull('cheque_cleared_at'),
                    'due' => $w->where('status', 'issued')->whereNull('cheque_cleared_at')->whereDate('cheque_date', '<=', $today),
                    'cleared' => $w->whereNotNull('cheque_cleared_at'),
                    'bounced' => $w->whereNotNull('cheque_bounced_at'),
                    default => $w,
                };
            });

            if ($q !== '') {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
                $query->where(fn ($w) => $w->where('cheque_number', 'like', $like)->orWhere('voucher_number', 'like', $like));
            }

            foreach ($query->get() as $v) {
                $party = $v->client?->name ?? $v->supplier?->name ?? ($v->payee_name ?? $v->party_name ?? null);
                $rows->push([
                    'direction' => $dir,
                    'voucher' => $v,
                    'party' => $party,
                    'amount' => (float) $v->amount,
                    'state' => $this->state($v),
                ]);
            }
        }

        $rows = $rows->sortBy(fn ($r) => $r['voucher']->cheque_date?->toDateString() ?? '9999')->values();

        $open = $rows->filter(fn ($r) => in_array($r['state'], ['upcoming', 'due'], true));

        return view('user.cheques.index', [
            'rows' => $rows,
            'direction' => $direction,
            'status' => $status,
            'q' => $q,
            'receivable' => (float) $open->where('direction', 'in')->sum('amount'),
            'payable' => (float) $open->where('direction', 'out')->sum('amount'),
            'dueCount' => $open->where('state', 'due')->count(),
        ]);
    }

    public function clear(Request $request, string $direction, string $voucher, LedgerPostingService $ledger)
    {
        [$controller, $model, $param] = $this->resolve($direction);
        $record = $model::findOrFail($voucher);
        $request->merge(['cheque_cleared_at' => $request->input('cheque_cleared_at', now()->toDateString())]);

        return app($controller)->markChequeCleared($request, $record, $ledger);
    }

    public function bounce(string $direction, string $voucher, LedgerPostingService $ledger)
    {
        [$controller, $model] = $this->resolve($direction);
        $record = $model::findOrFail($voucher);

        abort_unless($record->method === 'cheque', 404);

        if ($record->cheque_cleared_at) {
            return back()->with('status', __('This cheque has already cleared. Post a manual journal entry for a correction instead.'));
        }

        if ($record->status !== 'issued') {
            return back()->with('status', __('Only an issued cheque can be bounced.'));
        }

        $result = app($controller)->void($record, $ledger);

        if ($record->fresh()->status === 'void') {
            $record->update(['cheque_bounced_at' => now()->toDateString()]);

            return back()->with('status', __('Cheque marked as bounced and the voucher was voided. The invoice or bill balance is open again.'));
        }

        return $result;
    }

    /** upcoming | due | cleared | bounced | void */
    private function state($v): string
    {
        if ($v->cheque_bounced_at) {
            return 'bounced';
        }
        if ($v->cheque_cleared_at) {
            return 'cleared';
        }
        if ($v->status !== 'issued') {
            return 'void';
        }

        return $v->cheque_date && $v->cheque_date->lte(now()->endOfDay()) ? 'due' : 'upcoming';
    }

    private function resolve(string $direction): array
    {
        abort_unless(in_array($direction, ['in', 'out'], true), 404);

        return $direction === 'in'
            ? [ReceiptVoucherController::class, ReceiptVoucher::class, 'receiptVoucher']
            : [PaymentVoucherController::class, PaymentVoucher::class, 'paymentVoucher'];
    }
}
