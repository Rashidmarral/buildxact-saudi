@component('mail::message')
# {{ __('Overdue invoices') }}

{{ __('Dear :name,', ['name' => $client->name]) }}

{{ __('Our records show the following invoices from :company are past their due date. Please arrange payment, or contact us if you have already paid.', ['company' => $company->name]) }}

@component('mail::table')
| {{ __('Invoice') }} | {{ __('Due date') }} | {{ __('Days overdue') }} | {{ __('Balance due') }} |
|:---|:---|---:|---:|
@foreach ($invoices as $invoice)
| {{ $invoice->invoice_number }} | {{ $invoice->due_date->format('Y-m-d') }} | {{ $invoice->daysOverdue() }} | {{ \App\Support\Money::format($invoice->balanceDue()) }} |
@endforeach
| **{{ __('Total overdue') }}** | | | **{{ \App\Support\Money::format($total) }}** |
@endcomponent

{{ __('Thank you,') }}<br>
{{ $company->name }}
@endcomponent
