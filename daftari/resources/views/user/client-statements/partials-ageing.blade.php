@if (! empty($ageing))
    <table class="ageing">
        <thead>
            <tr>
                <th>{{ __('Current') }}</th>
                <th>{{ __('1–30 days') }}</th>
                <th>{{ __('31–60 days') }}</th>
                <th>{{ __('61–90 days') }}</th>
                <th>{{ __('Over 90 days') }}</th>
                @if (abs($ageing['other']) > 0.004)<th>{{ __('Other') }}</th>@endif
            </tr>
        </thead>
        <tbody>
            <tr>
                @foreach ($ageing['buckets'] as $amount)
                    <td>{{ number_format($amount, 2) }}</td>
                @endforeach
                @if (abs($ageing['other']) > 0.004)<td>{{ number_format($ageing['other'], 2) }}</td>@endif
            </tr>
        </tbody>
    </table>
@endif
