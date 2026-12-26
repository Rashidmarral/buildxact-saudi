@component('mail::message')
# {{ $typeLabel }} {{ $quotation->quotation_number }}

@if (! empty($customBody))
{!! $customBody !!}
@else
{{ __('Dear :name,', ['name' => $client->name]) }}

{{ __('Please find attached :type :number from :company.', ['type' => strtolower($typeLabel), 'number' => $quotation->quotation_number, 'company' => $company->name]) }}
@endif

@if (! empty($personalNote))
> {{ $personalNote }}

@endif
@component('mail::table')
| | |
|:---|---:|
| {{ __('Issue date') }} | {{ $quotation->issue_date->format('Y-m-d') }} |
@if ($quotation->expiry_date)
| {{ __('Valid until') }} | {{ $quotation->expiry_date->format('Y-m-d') }} |
@endif
| {{ __('Subtotal') }} | {{ \App\Support\Money::format($quotation->subtotal) }} |
| {{ __('VAT') }} | {{ \App\Support\Money::format($quotation->vat_total) }} |
| **{{ __('Total') }}** | **{{ \App\Support\Money::format($quotation->total) }}** |
@endcomponent

{{ __('The full document is attached as a PDF.') }}

@component('mail::button', ['url' => route('public.quotations.show', ['id' => $quotation->id, 'token' => $quotation->public_token])])
{{ __('View & respond online') }}
@endcomponent

{{ __('Thank you for your business.') }}<br>
{{ $company->name }}
@endcomponent
