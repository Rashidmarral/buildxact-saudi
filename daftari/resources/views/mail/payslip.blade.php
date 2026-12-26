@component('mail::message')
# {{ __('Payslip') }}

{{ __('Dear :name,', ['name' => $employee->full_name]) }}

{{ __('Your payslip for payroll run :run is attached to this email.', ['run' => $payrollRun->run_number]) }}

{{ __('Please keep this document confidential. Contact HR if anything looks incorrect.') }}

{{ __('Regards') }},<br>
{{ $company->name }}
@endcomponent
