@extends('layouts.app')

@section('title', $client->name)

@section('content')
@php
    $money = fn ($v) => \App\Support\Money::format($v);
    $limit = $overview['credit_limit'];
@endphp
<div class="mb-6 flex flex-wrap items-start justify-between gap-3">
    <div>
        <h1 class="text-xl font-semibold text-slate-900">{{ $client->name }}</h1>
        <p class="mt-1 text-sm text-slate-500">
            {{ $client->client_code }} · {{ $client->type === 'individual' ? __('Individual') : __('Company') }}
            @if ($client->vat_number) · {{ __('VAT') }} {{ $client->vat_number }} @endif
            @if ($client->credit_hold ?? false) · <span class="font-medium text-red-600">{{ __('On credit hold') }}</span> @endif
        </p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <a href="{{ route('app.invoices.create') }}?client_id={{ $client->id }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('New invoice') }}</a>
        @if ($canSeeStatements)
            <a href="{{ route('app.client-statements.show', $client) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Statement') }}</a>
        @endif
        <a href="{{ route('app.clients.edit', $client) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Edit') }}</a>
    </div>
</div>

<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    @include('user.partials.overview-card', ['label' => __('Total invoiced'), 'value' => $money($overview['billed']), 'hint' => trans_choice(':n invoice|:n invoices', $overview['invoice_count'], ['n' => $overview['invoice_count']])])
    @include('user.partials.overview-card', ['label' => __('Outstanding'), 'value' => $money($overview['outstanding']), 'tone' => $overview['outstanding'] > 0.004 ? 'text-slate-900' : 'text-slate-400', 'hint' => $limit ? __('Credit limit :limit', ['limit' => $money($limit)]) : null])
    @include('user.partials.overview-card', ['label' => __('Overdue'), 'value' => $money($overview['overdue']), 'tone' => $overview['overdue'] > 0.004 ? 'text-red-600' : 'text-slate-400', 'hint' => $overview['overdue_count'] ? trans_choice(':n invoice, oldest :d day late|:n invoices, oldest :d days late', $overview['overdue_count'], ['n' => $overview['overdue_count'], 'd' => $overview['oldest_overdue_days']]) : __('Nothing overdue')])
    @include('user.partials.overview-card', ['label' => __('Average days to pay'), 'value' => $overview['avg_days_to_pay'] !== null ? number_format($overview['avg_days_to_pay'], 1) : '—', 'hint' => __('Invoices paid in the last 12 months')])
</div>

<div class="mt-4 grid gap-4 sm:grid-cols-2">
    @include('user.partials.overview-card', ['label' => __('Last invoice'), 'value' => $overview['last_invoice_date']?->format('Y-m-d') ?? '—'])
    @include('user.partials.overview-card', ['label' => __('Last payment received'), 'value' => $overview['last_payment_date']?->format('Y-m-d') ?? '—'])
</div>

@if ($limit && $overview['outstanding'] > $limit)
    <p class="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700">{{ __('This client owes more than their credit limit.') }}</p>
@endif

<div class="mt-6 grid gap-6 lg:grid-cols-3">
    <div class="lg:col-span-2 overflow-hidden rounded-2xl border border-slate-200/70 bg-white shadow-sm">
        <h2 class="border-b border-slate-100 px-5 py-3 text-sm font-semibold text-slate-700">{{ __('Recent invoices') }}</h2>
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500">
                    <th class="px-5 py-2 font-medium">{{ __('Number') }}</th>
                    <th class="px-5 py-2 font-medium">{{ __('Date') }}</th>
                    <th class="px-5 py-2 font-medium">{{ __('Due') }}</th>
                    <th class="px-5 py-2 font-medium text-end">{{ __('Total') }}</th>
                    <th class="px-5 py-2 font-medium text-end">{{ __('Balance') }}</th>
                    <th class="px-5 py-2 font-medium">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($overview['recent'] as $invoice)
                    <tr class="border-t border-slate-50 hover:bg-slate-50">
                        <td class="px-5 py-2"><a href="{{ route('app.invoices.show', $invoice) }}" class="font-medium text-brand-700 hover:underline">{{ $invoice->invoice_number }}</a></td>
                        <td class="px-5 py-2 text-slate-500">{{ $invoice->issue_date?->format('Y-m-d') }}</td>
                        <td class="px-5 py-2 {{ $invoice->isOverdue() ? 'text-red-600 font-medium' : 'text-slate-500' }}">{{ $invoice->due_date?->format('Y-m-d') ?? '—' }}</td>
                        <td class="px-5 py-2 text-end">{{ $money($invoice->total) }}</td>
                        <td class="px-5 py-2 text-end">{{ $invoice->balanceDue() > 0.004 ? $money($invoice->balanceDue()) : '—' }}</td>
                        <td class="px-5 py-2">@include('user.invoices.partials.status-badge', ['status' => $invoice->status, 'amountPaid' => $invoice->amount_paid])</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-8 text-center text-slate-400">{{ __('No invoices for this client yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="space-y-4">
        <div class="rounded-2xl border border-slate-200/70 bg-white p-5 shadow-sm text-sm">
            <h2 class="mb-2 text-sm font-semibold text-slate-700">{{ __('Contact') }}</h2>
            <dl class="space-y-1 text-slate-600">
                @if ($client->email)<div>{{ $client->email }}</div>@endif
                @if ($client->phone || $client->mobile)<div>{{ $client->mobile ?: $client->phone }}</div>@endif
                @if ($client->payment_terms_days !== null)<div class="text-slate-500">{{ __('Payment terms') }}: {{ $client->payment_terms_days }} {{ __('days') }}</div>@endif
                @if (! $client->email && ! $client->phone && ! $client->mobile)<div class="text-slate-400">{{ __('No contact details saved.') }}</div>@endif
            </dl>
            @if ($client->contacts->isNotEmpty())
                <ul class="mt-3 space-y-1 border-t border-slate-100 pt-3">
                    @foreach ($client->contacts as $contact)
                        <li><span class="font-medium text-slate-700">{{ $contact->name }}</span> <span class="text-slate-400">{{ $contact->email ?: $contact->phone }}</span></li>
                    @endforeach
                </ul>
            @endif
        </div>
        @if ($client->notes)
            <div class="rounded-2xl border border-slate-200/70 bg-white p-5 text-sm shadow-sm">
                <h2 class="mb-2 text-sm font-semibold text-slate-700">{{ __('Notes') }}</h2>
                <p class="whitespace-pre-line text-slate-600">{{ $client->notes }}</p>
            </div>
        @endif
    </div>
</div>
@endsection
