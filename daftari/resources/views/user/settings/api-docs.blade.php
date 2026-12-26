@extends('layouts.app')

@section('title', __('API documentation'))

@section('content')
<div class="max-w-5xl space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-lg font-semibold text-slate-900">{{ __('API documentation') }}</h1>
            <p class="text-sm text-slate-500 mt-1">{{ __('A JSON REST API for reading your data and creating clients from your own systems.') }}</p>
        </div>
        <a href="{{ route('app.settings.api-tokens') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Manage API tokens') }}</a>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
        <h2 class="font-semibold text-slate-900">{{ __('Getting started') }}</h2>
        <dl class="grid sm:grid-cols-[10rem_1fr] gap-x-4 gap-y-3 text-sm">
            <dt class="font-medium text-slate-600">{{ __('Base URL') }}</dt><dd><code class="rounded bg-slate-100 px-1.5 py-0.5" dir="ltr">{{ $baseUrl }}</code></dd>
            <dt class="font-medium text-slate-600">{{ __('Authentication') }}</dt><dd class="text-slate-600">{{ __('Create a token under Settings → API tokens, then send it on every request as a bearer token. A read-only token can call every GET endpoint; creating data needs a read & write token. A token only ever reaches what its owner can reach in the app.') }}</dd>
            <dt class="font-medium text-slate-600">{{ __('Rate limit') }}</dt><dd class="text-slate-600">{{ __('60 requests per minute per user, and calls count against your plan\'s API allowance. Over the limit you get 429.') }}</dd>
            <dt class="font-medium text-slate-600">{{ __('Pagination') }}</dt><dd class="text-slate-600">{{ __('List endpoints return Laravel-style pages: data, current_page, last_page, per_page, total, next_page_url. Use page and per_page (max 100).') }}</dd>
            <dt class="font-medium text-slate-600">{{ __('Errors') }}</dt><dd class="text-slate-600">{{ __('401 bad or missing token · 403 the owner lacks permission, or your plan has no API · 404 not found (or not in your company) · 422 validation failed (see errors) · 429 slow down.') }}</dd>
        </dl>
        <pre class="overflow-x-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100" dir="ltr">curl {{ $baseUrl }}/invoices?per_page=10 \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json"</pre>
    </div>

    @foreach ($groups as $group => $endpoints)
        <div class="bg-white rounded-xl border border-slate-100">
            <h2 class="px-6 pt-5 pb-3 font-semibold text-slate-900">{{ __($group) }}</h2>
            <div class="divide-y divide-slate-100">
                @foreach ($endpoints as $name => $e)
                    <div class="px-6 py-4" id="{{ $name }}">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded px-2 py-0.5 text-xs font-bold {{ $e['method'] === 'GET' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700' }}">{{ $e['method'] }}</span>
                            <code class="text-sm text-slate-800" dir="ltr">/api/v1{{ $e['path'] }}</code>
                            <span class="text-sm text-slate-500">— {{ $e['title'] }}</span>
                        </div>
                        <p class="mt-2 text-sm text-slate-600">{{ $e['desc'] }}</p>

                        @if (! empty($e['params']))
                            <p class="mt-3 text-xs font-semibold uppercase tracking-wide text-slate-400">{{ __('Query parameters') }}</p>
                            <dl class="mt-1 text-sm">@foreach ($e['params'] as $k => $v)<div class="flex gap-3 py-0.5"><dt><code class="text-slate-800" dir="ltr">{{ $k }}</code></dt><dd class="text-slate-500">{{ $v }}</dd></div>@endforeach</dl>
                        @endif
                        @if (! empty($e['body']))
                            <p class="mt-3 text-xs font-semibold uppercase tracking-wide text-slate-400">{{ __('JSON body') }}</p>
                            <dl class="mt-1 text-sm">@foreach ($e['body'] as $k => $v)<div class="flex gap-3 py-0.5"><dt><code class="text-slate-800" dir="ltr">{{ $k }}</code></dt><dd class="text-slate-500">{{ $v }}</dd></div>@endforeach</dl>
                            <pre class="mt-3 overflow-x-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100" dir="ltr">curl -X POST {{ $baseUrl }}{{ $e['path'] }} \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"type":"company","name":"Acme Trading","email":"accounts@acme.example"}'</pre>
                        @endif
                        @if (! empty($e['fields']))
                            <p class="mt-3 text-xs font-semibold uppercase tracking-wide text-slate-400">{{ __('Response fields') }}</p>
                            <p class="mt-1 text-sm text-slate-600" dir="ltr">@foreach ($e['fields'] as $f)<code class="mr-1.5 rounded bg-slate-100 px-1.5 py-0.5 text-xs">{{ $f }}</code>@endforeach</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endforeach

    <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-3">
        <h2 class="font-semibold text-slate-900">{{ __('Webhooks') }}</h2>
        <p class="text-sm text-slate-600">{{ __('Instead of polling, add an endpoint under Settings → Webhooks and we POST a JSON payload to it when something happens. Events:') }}
            @foreach ($events as $ev)<code class="mx-0.5 rounded bg-slate-100 px-1.5 py-0.5 text-xs" dir="ltr">{{ $ev }}</code>@endforeach
        </p>
        <p class="text-sm text-slate-600">{{ __('Each delivery carries two headers: X-Daftari-Event (the event name) and X-Daftari-Signature (sha256= followed by the HMAC-SHA256 of the raw request body, keyed with your webhook secret). Recompute it on your side and compare before trusting the payload.') }}</p>
        <pre class="overflow-x-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100" dir="ltr">$expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
$valid = hash_equals($expected, $_SERVER['HTTP_X_DAFTARI_SIGNATURE']);</pre>
    </div>
</div>
@endsection
