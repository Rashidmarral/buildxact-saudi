@php
    $colors = [
        'draft' => 'bg-slate-100 text-slate-600',
        'issued' => 'bg-blue-50 text-blue-700',
        'accepted' => 'bg-emerald-50 text-emerald-700',
        'converted' => 'bg-purple-50 text-purple-700',
        'expired' => 'bg-accent-50 text-accent-700',
        'rejected' => 'bg-red-50 text-red-700',
        'pending_approval' => 'bg-accent-50 text-accent-700',
        'superseded' => 'bg-slate-100 text-slate-500',
    ];
    $labels = [
        'draft' => __('Draft'),
        'issued' => __('Issued'),
        'accepted' => __('Accepted'),
        'converted' => __('Converted'),
        'expired' => __('Expired'),
        'rejected' => __('Rejected'),
        'pending_approval' => __('Pending approval'),
        'superseded' => __('Superseded'),
    ];
@endphp
<span class="inline-block rounded-full px-2.5 py-1 text-xs font-medium {{ $colors[$status] ?? 'bg-slate-100 text-slate-600' }}">
    {{ $labels[$status] ?? $status }}
</span>
