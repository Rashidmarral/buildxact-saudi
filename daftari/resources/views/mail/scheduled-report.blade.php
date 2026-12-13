<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; color: #1e293b;">
    <h2 style="margin-bottom: 4px;">{{ $report['title'] }}</h2>
    <p style="margin-top: 0; color: #64748b;">{{ $company->name }} · {{ $report['subtitle'] }}</p>
    <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; width: 100%; max-width: 560px;">
        @foreach ($report['rows'] as [$label, $amount])
            <tr style="border-bottom: 1px solid #e2e8f0;">
                <td style="{{ $amount === null ? 'font-weight: bold; padding-top: 12px;' : '' }}">{!! nl2br(e($label)) !!}</td>
                <td style="text-align: right;">{{ $amount === null ? '' : number_format((float) $amount, 2) }}</td>
            </tr>
        @endforeach
    </table>
    <p style="color: #94a3b8; font-size: 12px; margin-top: 24px;">{{ __('The same figures are attached as a CSV file.') }}</p>
</body>
</html>
