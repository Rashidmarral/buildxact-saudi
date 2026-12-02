@php
    // "Add a default 'Unpaid' status for new invoices... (currently only
    // 'Paid' and 'Partially Paid' exist)" — a freshly sent invoice with
    // nothing paid against it yet used to read as "Sent", the same label
    // a draft-just-issued and a long-overdue-but-untouched invoice would
    // both also show, with no way to tell "nothing paid" apart from
    // "workflow status: sent". Purely a display relabel: the stored
    // `status` column itself is untouched (still 'sent'), so every
    // existing ->where('status', 'sent') filter/report keeps working
    // exactly as before.
    $displayStatus = ($status === 'sent' && isset($amountPaid) && (float) $amountPaid <= 0.004) ? 'unpaid' : $status;

    $colors = [
        'draft' => 'bg-slate-100 text-slate-600',
        'sent' => 'bg-blue-50 text-blue-700',
        'unpaid' => 'bg-amber-50 text-amber-700',
        'pending' => 'bg-sky-50 text-sky-700',
        'paid' => 'bg-emerald-50 text-emerald-700',
        'partially_paid' => 'bg-accent-50 text-accent-700',
        'overdue' => 'bg-red-50 text-red-700',
        'cancelled' => 'bg-slate-100 text-slate-400',
        'pending_approval' => 'bg-accent-50 text-accent-700',
    ];
    $labels = [
        'draft' => __('Draft'),
        'sent' => __('Sent'),
        'unpaid' => __('Unpaid'),
        'pending' => __('Pending'),
        'paid' => __('Paid'),
        'partially_paid' => __('Partially paid'),
        'overdue' => __('Overdue'),
        'cancelled' => __('Cancelled'),
        'pending_approval' => __('Pending approval'),
    ];
@endphp
<span class="inline-block rounded-full px-2.5 py-1 text-xs font-medium {{ $colors[$displayStatus] ?? 'bg-slate-100 text-slate-600' }}">
    {{ $labels[$displayStatus] ?? $displayStatus }}
</span>
