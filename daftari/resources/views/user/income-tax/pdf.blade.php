<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Support\Locales::dir(app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<style>
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 12px; color: #1e293b; }
    h1 { font-size: 18px; margin-bottom: 2px; }
    p.sub { color: #64748b; margin-top: 0; }
    p.notice { color: #92400e; background: #fffbeb; border: 1px solid #fde68a; padding: 8px 10px; border-radius: 6px; }
    table { width: 100%; border-collapse: collapse; margin-top: 14px; }
    td { padding: 5px 6px; }
    td.amount { text-align: {{ app()->getLocale() === 'ar' ? 'left' : 'right' }}; }
    tr.total td { border-top: 1px solid #cbd5e1; font-weight: bold; }
    tr.due td { font-weight: bold; font-size: 14px; color: #0f766e; }
</style>
</head>
<body>
    <h1>{{ $company->name }}</h1>
    <p class="sub">{{ __('Income Tax Estimate') }} — {{ __('Period ending') }} {{ $calculation->period_end_date->format('Y-m-d') }}</p>

    <p class="notice">{{ __('This is an estimate for internal planning only. Your official income tax return must be filed and verified through ZATCA\'s own portal — consult a qualified tax adviser before relying on this figure.') }}</p>

    <table>
        <tr><td>{{ __('Profit before tax') }}</td><td class="amount">{{ number_format($calculation->profit_before_tax, 2) }}</td></tr>
        <tr><td>{{ __('Disallowed expenses') }}</td><td class="amount">+ {{ number_format($calculation->disallowed_expenses, 2) }}</td></tr>
        <tr><td>{{ __('Other adjustments') }}</td><td class="amount">{{ $calculation->other_adjustments >= 0 ? '+' : '' }} {{ number_format($calculation->other_adjustments, 2) }}</td></tr>
        <tr class="total"><td>{{ __('Taxable profit') }}</td><td class="amount">{{ number_format($calculation->taxable_profit, 2) }}</td></tr>
        <tr><td>{{ __('Non-Saudi / non-GCC ownership') }}</td><td class="amount">{{ number_format($calculation->non_saudi_ownership_percent, 2) }}%</td></tr>
        <tr><td>{{ __('Rate') }}</td><td class="amount">{{ __('20% (Income Tax Law)') }}</td></tr>
        <tr class="due"><td>{{ __('Tax due') }}</td><td class="amount">SAR {{ number_format($calculation->tax_due, 2) }}</td></tr>
    </table>
</body>
</html>
