@component('mail::message')
# {{ __('Payment received') }}

{{ __('Dear :name,', ['name' => $client->name]) }}

{{ __('Thank you — :company has received your payment of :amount :currency for invoice :number.', ['company' => $company->name, 'amount' => \App\Support\Money::format($payment->amount), 'currency' => $invoice->currency, 'number' => $invoice->invoice_number]) }}

@component('mail::table')
| | |
|:---|---:|
| {{ __('Invoice') }} | {{ $invoice->invoice_number }} |
| {{ __('Payment date') }} | {{ optional($payment->paid_at)->format('Y-m-d') }} |
@if ($payment->method)
| {{ __('Method') }} | {{ $payment->method }} |
@endif
| {{ __('Invoice total') }} | {{ \App\Support\Money::format($invoice->total) }} |
| **{{ __('Balance remaining') }}** | **{{ \App\Support\Money::format(max(0, $invoice->balanceDue())) }}** |
@endcomponent

@if ($invoice->public_token)
@component('mail::button', ['url' => route('public.invoices.show', ['id' => $invoice->id, 'token' => $invoice->public_token])])
{{ __('View invoice') }}
@endcomponent
@endif

{{ __('Thank you for your business.') }}<br>
{{ $company->name }}
@endcomponent
