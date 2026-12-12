@php
    $activeWriteOffs = $invoice->writeOffs->where('status', 'active');
    $writeOffAccounts = $invoice->balanceDue() > 0 && in_array($invoice->status, ['sent', 'partially_paid'], true)
        ? \App\Models\Account::where('type', 'expense')->where('is_active', true)->orderBy('code')->get()
        : collect();
@endphp
@php
    $roundTol = (float) auth()->user()->company->rounding_tolerance;
    $canRoundOff = $roundTol > 0 && in_array($invoice->status, ['sent', 'partially_paid', 'overdue'], true) && $invoice->balanceDue() > 0.004 && $invoice->balanceDue() <= $roundTol + 0.004;
@endphp
@if ($canRoundOff)
    <div class="mt-6 rounded-lg border border-amber-200 bg-amber-50 p-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-amber-800">{{ __('Only :amount is left on this invoice — within your cash rounding tolerance.', ['amount' => number_format($invoice->balanceDue(), 2)]) }}</p>
        <form method="POST" action="{{ route('app.invoices.round-off', $invoice) }}" data-confirm="{{ __('Settle the remaining rounding difference? It is booked to expenses and the balance is cleared.') }}">@csrf
            <button class="rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">{{ __('Settle rounding difference') }}</button>
        </form>
    </div>
@endif
@if ($activeWriteOffs->isNotEmpty() || $writeOffAccounts->isNotEmpty())
    <div class="mt-6 rounded-lg border border-slate-100 p-4">
        <h4 class="text-sm font-semibold text-slate-800">{{ __('Bad debt write-off') }}</h4>
        @if ($errors->has('write_off'))<p class="text-sm text-red-600 mt-1">{{ $errors->first('write_off') }}</p>@endif
        @foreach ($activeWriteOffs as $w)
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
                <span>{{ $w->written_off_on->format('Y-m-d') }} · {{ number_format((float) $w->amount, 2) }} — {{ $w->reason }}</span>
                <form method="POST" action="{{ route('app.invoices.write-offs.reverse', [$invoice, $w]) }}" data-confirm="{{ __('Reverse this write-off? The balance becomes receivable again.') }}">@csrf
                    <button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Reverse') }}</button>
                </form>
            </div>
        @endforeach
        @if ($writeOffAccounts->isNotEmpty())
            <form method="POST" action="{{ route('app.invoices.write-offs.store', $invoice) }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf
                <input type="number" step="0.01" min="0.01" max="{{ $invoice->balanceDue() }}" name="amount" value="{{ $invoice->balanceDue() }}" required class="w-32 rounded-lg border border-slate-200 text-sm">
                <select name="expense_account_id" required class="rounded-lg border border-slate-200 text-sm" data-searchable>
                    <option value="">{{ __('Bad debt expense account') }}</option>
                    @foreach ($writeOffAccounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>@endforeach
                </select>
                <input type="date" name="written_off_on" value="{{ now()->toDateString() }}" required class="rounded-lg border border-slate-200 text-sm">
                <input name="reason" required maxlength="500" placeholder="{{ __('Reason') }}" class="rounded-lg border border-slate-200 text-sm">
                <button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50">{{ __('Write off') }}</button>
            </form>
            <p class="mt-2 text-xs text-slate-400">{{ __('This does not adjust VAT. To recover output VAT on a bad debt, issue a credit note instead.') }}</p>
        @endif
    </div>
@endif
