@php
    $depositApps = $invoice->depositApplications()->with('receiptVoucher')->get();
    $availableDeposits = $invoice->balanceDue() > 0 && in_array($invoice->status, ['sent', 'partially_paid'], true)
        ? \App\Models\ReceiptVoucher::where('client_id', $invoice->client_id)->where('is_customer_deposit', true)->where('status', 'issued')->get()->filter(fn ($v) => $v->depositRemaining() > 0.004)
        : collect();
@endphp
@if ($depositApps->isNotEmpty() || $availableDeposits->isNotEmpty())
    <div class="mt-6 rounded-lg border border-slate-100 p-4">
        <h4 class="text-sm font-semibold text-slate-800">{{ __('Customer deposits') }}</h4>
        @if ($errors->has('deposit'))<p class="text-sm text-red-600 mt-1">{{ $errors->first('deposit') }}</p>@endif
        @foreach ($depositApps as $app)
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
                <span>{{ $app->applied_on->format('Y-m-d') }} · {{ number_format((float) $app->amount, 2) }} — {{ __('deposit :number', ['number' => $app->receiptVoucher->voucher_number]) }}</span>
                <form method="POST" action="{{ route('app.invoices.deposits.destroy', [$invoice, $app]) }}" data-confirm="{{ __('Remove this deposit application? The amount returns to the deposit and the invoice balance is due again.') }}">@csrf @method('DELETE')
                    <button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Remove') }}</button>
                </form>
            </div>
        @endforeach
        @if ($availableDeposits->isNotEmpty())
            <form method="POST" action="{{ route('app.invoices.deposits.store', $invoice) }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf
                <select name="receipt_voucher_id" required class="rounded-lg border border-slate-200 text-sm">
                    @foreach ($availableDeposits as $v)<option value="{{ $v->id }}">{{ $v->voucher_number }} — {{ number_format($v->depositRemaining(), 2) }} {{ __('available') }}</option>@endforeach
                </select>
                <input type="number" step="0.01" min="0.01" name="amount" value="{{ min($invoice->balanceDue(), $availableDeposits->first()->depositRemaining()) }}" required class="w-32 rounded-lg border border-slate-200 text-sm">
                <button class="rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Apply deposit') }}</button>
            </form>
        @endif
    </div>
@endif
