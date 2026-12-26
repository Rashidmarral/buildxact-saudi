@component('mail::message')
# {{ __('Statement of Account') }}

{{ __('Dear :name,', ['name' => $supplier->name]) }}

{{ __('Please find attached our statement of account for your supplier account with :company. Kindly compare it with your own records.', ['company' => $company->name]) }}

@component('mail::table')
| | |
|:---|---:|
| **{{ $closingBalance < 0 ? __('You owe us') : __('We owe you') }}** | **{{ \App\Support\Money::format(abs($closingBalance), $currency) }}** |
@endcomponent

{{ __('If any figure differs from your records, please reply with your statement so we can reconcile it before the next payment.') }}

{{ __('Thank you.') }}<br>
{{ $company->name }}
@endcomponent
