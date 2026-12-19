@php($logoData = $embed($company->logo_path ?? null))
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
@include('documents.print.partials.report.styles')
</style>
</head>
<body>

@include('documents.print.partials.report.header', ['titleEn' => __('PROJECT PROFITABILITY'), 'titleAr' => 'ربحية المشاريع', 'template' => $template ?? null])
@include('documents.print.partials.report.footer-banner', ['template' => $template ?? null])

@include('documents.print.partials.report.period-banner', ['period' => $period])

<table class="data-table" style="margin-top: 16px;">
    <thead>
        <tr>
            <th>{{ __('Project') }}</th>
            <th class="num">{{ __('Revenue') }}</th>
            <th class="num">{{ __('COGS') }}</th>
            <th class="num">{{ __('Direct Costs (Bills)') }}</th>
            <th class="num">{{ __('Gross Profit') }}</th>
            <th class="num">{{ __('Gross Margin %') }}</th>
            <th class="num">{{ __('Operating Expenses') }}</th>
            <th class="num">{{ __('Net Profit') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            <tr>
                <td>{{ $row['project']->code }} — {{ $row['project']->name }}</td>
                <td class="num">{{ number_format($row['revenue'], 2) }}</td>
                <td class="num">{{ number_format($row['cogs'], 2) }}</td>
                <td class="num">{{ number_format($row['directCosts'], 2) }}</td>
                <td class="num">{{ number_format($row['grossProfit'], 2) }}</td>
                <td class="num">{{ $row['grossMarginPercent'] !== null ? number_format($row['grossMarginPercent'], 1).'%' : '—' }}</td>
                <td class="num">{{ number_format($row['operatingExpenses'], 2) }}</td>
                <td class="num">{{ number_format($row['netProfit'], 2) }}</td>
            </tr>
        @endforeach
        <tr class="total-row">
            <td>{{ __('TOTAL') }}</td>
            <td class="num">{{ number_format($totalRevenue, 2) }}</td>
            <td class="num">{{ number_format($totalCogs, 2) }}</td>
            <td class="num">{{ number_format($totalDirectCosts, 2) }}</td>
            <td class="num">{{ number_format($totalGrossProfit, 2) }}</td>
            <td class="num"></td>
            <td class="num">{{ number_format($totalOperatingExpenses, 2) }}</td>
            <td class="num">{{ number_format($totalNetProfit, 2) }}</td>
        </tr>
    </tbody>
</table>

@include('documents.print.partials.report.footer', ['company' => $company])

</body>
</html>
