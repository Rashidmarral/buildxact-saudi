@component('mail::message')
# {{ __('Your quotation expires soon') }}

{{ __('Dear :name,', ['name' => $client->name]) }}

{{ __('Quotation :number from :company is valid until :date. If you would like to go ahead, please let us know before then.', ['number' => $quotation->quotation_number, 'company' => $company->name, 'date' => $quotation->expiry_date->format('Y-m-d')]) }}

@component('mail::table')
| | |
|:---|---:|
| {{ __('Quotation') }} | {{ $quotation->quotation_number }} |
| {{ __('Valid until') }} | {{ $quotation->expiry_date->format('Y-m-d') }} |
| **{{ __('Total') }}** | **{{ \App\Support\Money::format($quotation->total) }}** |
@endcomponent

@component('mail::button', ['url' => route('public.quotations.show', ['id' => $quotation->id, 'token' => $quotation->public_token])])
{{ __('View quotation') }}
@endcomponent

{{ __('Thank you,') }}<br>
{{ $company->name }}
@endcomponent
