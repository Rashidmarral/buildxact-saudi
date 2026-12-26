{{-- Unit-price cell content. When the line has a per-item discount, shows the
     original price struck through and the discount above the net price the
     customer pays; otherwise just the price. Inline styles so it renders the
     same in the browser and in mPDF. $money = format with the currency. --}}
@php
    $lpMoney = $money ?? false;
    $lpPre = isset($prefix) ? $prefix.' ' : '';
    $lpFmt = fn ($v) => $lpPre.($lpMoney ? \App\Support\Money::format($v) : number_format((float) $v, 2));
    $lpHas = method_exists($line, 'hasLineDiscount') && $line->hasLineDiscount();
@endphp
@if ($lpHas)
<span class="line-discount" style="color:#94a3b8;text-decoration:line-through;font-size:0.85em;">{{ $lpFmt($line->list_price) }}</span><br><span style="color:#b45309;font-size:0.8em;">-{{ number_format($line->discountPerUnit(), 2) }}@if ($line->discount_type === 'percent') ({{ rtrim(rtrim(number_format((float) $line->discount_value, 2), '0'), '.') }}%)@endif</span><br>
@endif
{{ $lpFmt($line->unit_price) }}
