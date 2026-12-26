{{-- Closing balance per account vs the comparison period. Dr balances are positive, Cr balances negative. --}}
<div class="mt-8 bg-white rounded-xl border border-slate-100 overflow-x-auto shadow-sm">
    <div class="px-5 py-4 border-b border-slate-100">
        <h3 class="text-sm font-semibold text-slate-900">{{ __('Comparison with :label', ['label' => $comparison['label']]) }}</h3>
        <p class="text-xs text-slate-500 mt-0.5">{{ $comparison['from'] }} → {{ $comparison['to'] }} · {{ __('Closing balance per account: debit positive, credit negative.') }}</p>
    </div>
    <table class="w-full text-sm">
        <thead><tr class="text-slate-500 bg-slate-50/80 border-b border-slate-200 text-xs">
            <th class="px-5 py-2 text-start font-semibold">{{ __('Account') }}</th>
            <th class="px-5 py-2 text-end font-semibold">{{ __('This period') }}</th>
            <th class="px-5 py-2 text-end font-semibold">{{ __('Comparison') }}</th>
            <th class="px-5 py-2 text-end font-semibold">{{ __('Change') }}</th>
            <th class="px-5 py-2 text-end font-semibold">%</th>
        </tr></thead>
        <tbody>
        @foreach ($comparison['groups'] as $group)
            <tr class="bg-slate-50"><td colspan="5" class="px-5 py-2 text-xs font-bold uppercase tracking-wide text-slate-600">{{ $group['label'] }}</td></tr>
            @foreach ($group['rows'] as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-5 py-2">{{ $r['code'] }} — {{ $r['name'] }}</td>
                    <td class="px-5 py-2 text-end tabular-nums">{{ number_format($r['current'], 2) }}</td>
                    <td class="px-5 py-2 text-end tabular-nums text-slate-500">{{ number_format($r['prior'], 2) }}</td>
                    <td class="px-5 py-2 text-end tabular-nums {{ $r['change'] == 0 ? 'text-slate-400' : '' }}">{{ number_format($r['change'], 2) }}</td>
                    <td class="px-5 py-2 text-end tabular-nums text-slate-500">{{ $r['percent'] === null ? '—' : number_format($r['percent'], 1).'%' }}</td>
                </tr>
            @endforeach
            <tr class="border-b-2 border-slate-100 font-semibold text-slate-700">
                <td class="px-5 py-2">{{ __('Total of :type', ['type' => $group['label']]) }}</td>
                <td class="px-5 py-2 text-end tabular-nums">{{ number_format($group['current'], 2) }}</td>
                <td class="px-5 py-2 text-end tabular-nums">{{ number_format($group['prior'], 2) }}</td>
                <td class="px-5 py-2 text-end tabular-nums">{{ number_format($group['current'] - $group['prior'], 2) }}</td>
                <td class="px-5 py-2"></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
