@component('mail::message')
# {{ __('New sign-in to your account') }}

{{ __('Hello :name,', ['name' => $user->name]) }}

{{ __('Your :company account was just signed in to from a device we have not seen before.', ['company' => $company->name]) }}

@component('mail::table')
| | |
|:---|:---|
| {{ __('Device') }} | {{ $device }} |
| {{ __('IP address') }} | {{ $ip ?? '—' }} |
| {{ __('Time') }} | {{ $at->format('Y-m-d H:i') }} ({{ config('app.timezone') }}) |
@endcomponent

{{ __('If this was you, you can ignore this email. If not, change your password right away and review your active sessions.') }}

{{ $company->name }}
@endcomponent
