<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Jobs\SyncCreditNoteToZatca;
use App\Models\AuditLog;
use App\Models\PosSale;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Pos\PosReturnService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class PosReturnController extends Controller
{
    public function create(PosSale $sale)
    {
        abort_unless($sale->status === 'completed', 404);
        $sale->loadMissing('items', 'payments', 'register', 'returns.creditNote');

        return view('user.pos.return', [
            'sale' => $sale,
            'remaining' => $sale->items->mapWithKeys(fn ($l) => [$l->id => max(0, round((float) $l->quantity - $sale->returnedQuantity($l->id), 3))]),
            'openShift' => $sale->register?->openShift(),
        ]);
    }

    public function store(Request $request, PosSale $sale, PosReturnService $service, LedgerPostingService $ledger)
    {
        $data = $request->validate([
            'quantities' => ['required', 'array'],
            'quantities.*' => ['nullable', 'numeric', 'min:0'],
            'refund_method' => ['required', Rule::in(['cash', 'card', 'other'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $return = $service->process($sale, $data['quantities'], $data['refund_method'], $data['reason'] ?? null, $ledger);
        } catch (RuntimeException|\InvalidArgumentException|\App\Exceptions\PeriodLockedException $e) {
            return back()->withErrors(['return' => $e->getMessage()])->withInput();
        }

        AuditLog::record('pos_sale.return', $sale, __('Returned items from POS sale :number (credit note :cn, :amount refunded)', [
            'number' => $sale->sale_number, 'cn' => $return->creditNote?->credit_note_number, 'amount' => number_format((float) $return->total, 2),
        ]));

        if ($return->creditNote && $sale->company->zatca_sync_frequency === 'instant') {
            SyncCreditNoteToZatca::dispatch($return->creditNote->id);
        }

        return redirect()->route('app.pos.sales.show', $sale)->with('status', __('Return recorded. :amount refunded and credit note :cn issued.', [
            'amount' => number_format((float) $return->total, 2), 'cn' => $return->creditNote?->credit_note_number,
        ]));
    }
}
