<div class="bg-white rounded-xl border border-slate-100">
    @if ($bills->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No bills yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium text-start">{{ __('Bill') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Date') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Due') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Total') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Balance') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($bills as $bill)
                    @php($due = $bill->balanceDue())
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-6 py-3 font-medium text-slate-900">{{ $bill->supplier_reference ?: $bill->bill_number }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $bill->bill_date?->format('Y-m-d') }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $bill->due_date?->format('Y-m-d') ?? '—' }}</td>
                        <td class="px-6 py-3">{{ \App\Support\Money::format($bill->total, $bill->currency) }}</td>
                        <td class="px-6 py-3">{{ \App\Support\Money::format(max(0, $due), $bill->currency) }}</td>
                        <td class="px-6 py-3">
                            @if ($due <= 0.004)
                                <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">{{ __('Paid') }}</span>
                            @elseif ($bill->due_date && $bill->due_date->isPast())
                                <span class="rounded-full bg-red-50 px-2 py-0.5 text-xs font-semibold text-red-700">{{ __('Overdue') }}</span>
                            @else
                                <span class="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-700">{{ __('Awaiting payment') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
