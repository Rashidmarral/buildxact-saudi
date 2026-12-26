{{--
    One section (e.g. "Direct income") of the comparison report: its
    categories, each with a subtotal and its accounts underneath.
    Expects: $section (label, isIncome, categories), $cols, and the
    $hasPrior / $pct / $tone helpers from the parent view.
--}}
<tr class="bg-slate-100">
    <td colspan="{{ $cols }}" class="px-5 py-2 text-xs font-bold uppercase tracking-wide text-slate-700">{{ $section['label'] }}</td>
</tr>
@forelse ($section['categories'] as $category)
    @php($change = $category['cur'] - $category['prior'])
    @php($p = $pct($category['cur'], $category['prior']))
    <tr class="border-b border-slate-100 bg-slate-50/60 font-semibold text-slate-700">
        <td class="px-5 py-2">{{ $category['label'] }}</td>
        <td class="px-5 py-2 text-end tabular-nums">{{ number_format($category['cur'], 2) }}</td>
        @if ($hasPrior)
            <td class="px-5 py-2 text-end tabular-nums">{{ number_format($category['prior'], 2) }}</td>
            <td class="px-5 py-2 text-end tabular-nums {{ $tone($change, $section['isIncome']) }}">{{ number_format($change, 2) }}</td>
            <td class="px-5 py-2 text-end tabular-nums {{ $tone($change, $section['isIncome']) }}">{{ $p === null ? '—' : number_format($p, 1).'%' }}</td>
        @endif
    </tr>
    @foreach ($category['rows'] as $r)
        @php($rChange = $r['cur'] - $r['prior'])
        @php($rp = $pct($r['cur'], $r['prior']))
        <tr class="border-b border-slate-50 text-slate-600">
            <td class="ps-9 pe-5 py-1.5">{{ $r['code'] }} — {{ $r['name'] }}</td>
            <td class="px-5 py-1.5 text-end tabular-nums">{{ number_format($r['cur'], 2) }}</td>
            @if ($hasPrior)
                <td class="px-5 py-1.5 text-end tabular-nums">{{ number_format($r['prior'], 2) }}</td>
                <td class="px-5 py-1.5 text-end tabular-nums {{ $tone($rChange, $section['isIncome']) }}">{{ number_format($rChange, 2) }}</td>
                <td class="px-5 py-1.5 text-end tabular-nums {{ $tone($rChange, $section['isIncome']) }}">{{ $rp === null ? '—' : number_format($rp, 1).'%' }}</td>
            @endif
        </tr>
    @endforeach
@empty
    <tr><td colspan="{{ $cols }}" class="px-5 py-3 text-center text-slate-400 text-xs">{{ __('None this period.') }}</td></tr>
@endforelse
