@php
    $colors = [
        'unpaid' => 'bg-amber-50 text-amber-700',
        'partially_paid' => 'bg-accent-50 text-accent-700',
        'paid' => 'bg-emerald-50 text-emerald-700',
    ];
    $labels = [
        'unpaid' => __('Unpaid'),
        'partially_paid' => __('Partially paid'),
        'paid' => __('Paid'),
    ];
@endphp
@if ($paymentStatus)
    <span class="inline-block rounded-full px-2.5 py-1 text-xs font-medium {{ $colors[$paymentStatus] ?? 'bg-slate-100 text-slate-600' }}">
        {{ $labels[$paymentStatus] ?? $paymentStatus }}
    </span>
@endif
