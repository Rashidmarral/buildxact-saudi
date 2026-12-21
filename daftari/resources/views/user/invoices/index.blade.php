@extends('layouts.app')

@section('title', __('Invoices'))

@section('content')
@include('user.partials.saved-views')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <form method="GET" class="flex items-center gap-2">
        <select name="status" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <option value="">{{ __('All statuses') }}</option>
            @foreach (['draft' => __('Draft'), 'sent' => __('Sent'), 'unpaid' => __('Unpaid'), 'paid' => __('Paid'), 'partially_paid' => __('Partially paid'), 'overdue' => __('Overdue'), 'cancelled' => __('Cancelled')] as $value => $label)
                <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @if ($salespersons->isNotEmpty())
            <select name="salesperson_id" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('All salespersons') }}</option>
                @foreach ($salespersons as $salesperson)
                    <option value="{{ $salesperson->id }}" @selected(request('salesperson_id') == $salesperson->id)>{{ $salesperson->name }}</option>
                @endforeach
            </select>
        @endif
    </form>
    <div class="flex items-center gap-2">
        <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
        <a href="{{ route('app.invoices.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New invoice') }}</a>
    </div>
</div>

@if ($salespersonTotals)
    <div class="flex items-center justify-between mb-4 px-1 text-sm">
        <p class="text-slate-500">{{ __('Invoices (filtered)') }}: <span class="font-semibold text-slate-900">{{ $salespersonTotals['count'] }}</span> &middot; {{ __('Total') }}: <span class="font-semibold text-slate-900">{{ \App\Support\Money::format($salespersonTotals['total']) }}</span> &middot; {{ __('VAT') }}: <span class="font-semibold text-slate-900">{{ \App\Support\Money::format($salespersonTotals['vat']) }}</span></p>
        <p class="text-xs text-slate-400">{{ __('Combine every salesperson\'s VAT for the figure actually filed with ZATCA.') }}@if ($salespersonTotals['foreignCount'] > 0) {{ __('Includes :count foreign-currency documents converted to :currency at their booking rate.', ['count' => $salespersonTotals['foreignCount'], 'currency' => Auth::user()->company->currency]) }}@endif</p>
    </div>
@endif

@if (! $invoices->isEmpty())
    <div x-data="bulkSelect()">
        @include('user.partials.bulk-actions-toolbar', [
            'formId' => 'bulk-invoices',
            'exportRoute' => route('app.invoices.bulk-export'),
            'extraActions' => [
                ['route' => route('app.invoices.bulk-pdf'), 'label' => __('Download PDFs (ZIP)'), 'confirm' => __('Download the selected documents as one ZIP of PDFs?')],
                ['route' => route('app.invoices.bulk-email'), 'label' => __('Email selected'), 'confirm' => __('Email the PDF of each selected invoice to its client?')],
                ['route' => route('app.invoices.bulk-remind'), 'label' => __('Send payment reminder'), 'confirm' => __('Send a payment reminder for each selected overdue invoice?')],
            ],
            'destroyRoute' => route('app.invoices.bulk-destroy'),
            'destroyLabel' => __('Delete selected'),
            'destroyConfirm' => __('Delete the selected invoices? Only draft, non-ZATCA-locked invoices will be removed.'),
        ])

        <x-list-toolbar :server-search="true" tag-type="invoice">
        <div class="bg-white rounded-xl border border-slate-100">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="w-10 px-6 py-3"><input type="checkbox" :checked="allChecked" @change="toggleAll($event.target.checked)"></th>
                        <th class="px-6 py-3 font-medium">{{ __('Invoice') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Client') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Salesperson') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Date') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Total') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Balance due') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Status') }}</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody x-ref="rows">
                    @foreach ($invoices as $invoice)
                        <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50 cursor-pointer" data-row-id="{{ $invoice->id }}" onclick="window.location='{{ route('app.invoices.show', $invoice) }}'">
                            <td class="px-6 py-3" onclick="event.stopPropagation()"><input type="checkbox" :checked="selected.includes('{{ $invoice->id }}')" @change="toggleOne('{{ $invoice->id }}', $event.target.checked)"></td>
                            <td class="px-6 py-3 font-medium text-brand-700">{{ $invoice->invoice_number }}</td>
                            <td class="px-6 py-3">{{ $invoice->displayClientName() }}</td>
                            <td class="px-6 py-3 text-slate-500">{{ $invoice->salesperson?->name ?: '—' }}</td>
                            <td class="px-6 py-3">{{ $invoice->issue_date->format('Y-m-d') }}</td>
                            <td class="px-6 py-3">{{ \App\Support\Money::format($invoice->total) }}</td>
                            <td class="px-6 py-3">{{ \App\Support\Money::format(max($invoice->balanceDue(), 0)) }}</td>
                            <td class="px-6 py-3">@include('user.invoices.partials.status-badge', ['status' => $invoice->status, 'amountPaid' => $invoice->amount_paid])@if ($invoice->disputed_at) <span class="ms-1 inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-700">{{ __('Disputed') }}</span>@endif</td>
                            <td class="px-6 py-3" onclick="event.stopPropagation()">
                                <x-row-actions>
                                    <x-icon-button menu href="{{ route('app.invoices.show', $invoice) }}" icon="eye" title="{{ __('View') }}" />
                                    @if ($invoice->status === 'draft')
                                        <x-icon-button menu href="{{ route('app.invoices.edit', $invoice) }}" icon="pencil" title="{{ __('Edit') }}" />
                                    @endif
                                    <x-icon-button menu href="{{ route('app.invoices.pdf', $invoice) }}" icon="printer" title="{{ __('Download PDF') }}" />
                                    @if ($invoice->isZatcaLocked())
                                        <x-icon-button menu href="{{ route('app.invoices.xml', $invoice) }}" icon="download" title="{{ __('Download XML') }}" />
                                    @endif
                                    @if ($invoice->client?->email)
                                        <form method="POST" action="{{ route('app.invoices.email', $invoice) }}">
                                            @csrf
                                            <x-icon-button menu type="submit" icon="mail" title="{{ __('Email invoice') }}" />
                                        </form>
                                    @endif
                                    @if (in_array($invoice->status, ['sent', 'partially_paid', 'paid', 'overdue']) && $invoice->remainingCreditableTotal() > 0.01)
                                        <x-icon-button menu href="{{ route('app.credit-notes.create', ['invoice_id' => $invoice->id]) }}" icon="document" title="{{ __('Create credit note') }}" />
                                    @endif
                                    @if (! in_array($invoice->status, ['draft', 'cancelled']) && ! $invoice->isZatcaLocked())
                                        <form method="POST" action="{{ route('app.invoices.cancel', $invoice) }}" data-confirm="{{ __('Cancel this invoice?') }}">
                                            @csrf
                                            <x-icon-button menu type="submit" icon="x-circle" color="amber" title="{{ __('Cancel') }}" />
                                        </form>
                                    @endif
                                    @if ($invoice->status === 'draft')
                                        <form method="POST" action="{{ route('app.invoices.destroy', $invoice) }}" data-confirm="{{ __('Delete this invoice?') }}">
                                            @csrf @method('DELETE')
                                            <x-icon-button menu type="submit" icon="trash" color="red" title="{{ __('Delete') }}" />
                                        </form>
                                    @endif
                                </x-row-actions>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        </x-list-toolbar>
    </div>
@else
    <div class="bg-white rounded-xl border border-slate-100">
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No invoices yet.') }}</p>
    </div>
@endif

@include('partials.pagination', ['paginator' => $invoices])
@endsection
