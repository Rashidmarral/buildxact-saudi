@component('mail::message')
# {{ __('Request for quotation') }} {{ $rfq->rfq_number }}

{{ __('Dear :name,', ['name' => $supplier->name]) }}

{{ __('We would like to receive your best price for the items below. Please reply with your unit prices, delivery time and how long the offer stays valid, quoting :number.', ['number' => $rfq->rfq_number]) }}

@component('mail::table')
| {{ __('Description') }} | {{ __('Quantity') }} |
|:---|---:|
@foreach ($rfq->items as $line)
| {{ $line->description }} | {{ rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.') }} {{ $line->unit?->label() }} |
@endforeach
@endcomponent

@if ($rfq->needed_by_date)
{{ __('Needed by') }}: **{{ $rfq->needed_by_date->format('Y-m-d') }}**<br>
@endif
@if ($rfq->response_deadline)
{{ __('Please reply by') }}: **{{ $rfq->response_deadline->format('Y-m-d') }}**
@endif

@if ($rfq->notes)
{{ $rfq->notes }}
@endif

{{ __('Thank you.') }}<br>
{{ $company->name }}
@endcomponent
