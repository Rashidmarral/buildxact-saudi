@component('mail::message')
# {{ __('Sign in to the supplier portal') }}

{{ __('Dear :name,', ['name' => $supplier->name]) }}

{{ __('Use the button below to see the status of your bills and payments with :company. This link expires in 15 minutes and can only be used once.', ['company' => $company->name]) }}

@component('mail::button', ['url' => $loginUrl])
{{ __('Sign in') }}
@endcomponent

{{ __("If you didn't request this, you can safely ignore this email.") }}
@endcomponent
