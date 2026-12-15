@component('mail::message')
# {{ $typeLabel }} {{ $number }}

{{ __('Dear :name,', ['name' => $name]) }}

{{ __('Please find attached :type :number from :company.', ['type' => strtolower($typeLabel), 'number' => $number, 'company' => $company->name]) }}

@if (! empty($rows))
@component('mail::table')
| | |
|:---|---:|
@foreach ($rows as $label => $value)
| {{ $label }} | {{ $value }} |
@endforeach
@endcomponent
@endif

{{ __('The full document is attached as a PDF.') }}

{{ __('Thank you for your business.') }}<br>
{{ $company->name }}
@endcomponent
