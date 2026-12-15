@component('mail::message')
# {{ __('Purchase order') }} {{ $order->po_number }}

{{ __('Dear :name,', ['name' => $supplier->name]) }}

{{ __('Please find attached purchase order :number from :company.', ['number' => $order->po_number, 'company' => $company->name]) }}

@component('mail::table')
| | |
|:---|---:|
| {{ __('Order date') }} | {{ $order->order_date->format('Y-m-d') }} |
@if ($order->expected_date)
| {{ __('Expected delivery') }} | {{ $order->expected_date->format('Y-m-d') }} |
@endif
| {{ __('Subtotal') }} | {{ \App\Support\Money::format($order->subtotal) }} |
| {{ __('VAT') }} | {{ \App\Support\Money::format($order->vat_total) }} |
| **{{ __('Total') }}** | **{{ \App\Support\Money::format($order->total) }}** |
@endcomponent

{{ __('The full order is attached as a PDF. Please quote the order number on your delivery note and invoice.') }}

{{ __('Thank you.') }}<br>
{{ $company->name }}
@endcomponent
