@extends('layouts.app')

@section('title', __('AI Document Drafting'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('AI Document Drafting') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Upload an invoice, receipt, or bank statement — the AI drafts a journal entry for you to review and approve before it posts.') }}</p>
    </div>
    <a href="{{ route('app.ai-documents.create') }}" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Upload a document') }}</a>
</div>

@if (session('status'))
    <div class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
@endif

<div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-slate-500 border-b border-slate-100 bg-slate-50/60">
                <th class="px-5 py-3 font-medium">{{ __('Document') }}</th>
                <th class="px-5 py-3 font-medium">{{ __('Classification') }}</th>
                <th class="px-5 py-3 font-medium">{{ __('Status') }}</th>
                <th class="px-5 py-3 font-medium">{{ __('Uploaded by') }}</th>
                <th class="px-5 py-3 font-medium">{{ __('Date') }}</th>
                <th class="px-5 py-3"></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($drafts as $draft)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-5 py-3 font-medium text-slate-800">{{ $draft->file_original_name }}</td>
                    <td class="px-5 py-3 text-slate-500">{{ $draft->classification ? ucfirst(str_replace('_', ' ', $draft->classification)) : '—' }}</td>
                    <td class="px-5 py-3">
                        @php($colors = ['processing' => 'bg-amber-50 text-amber-700', 'needs_review' => 'bg-brand-50 text-brand-700', 'approved' => 'bg-emerald-50 text-emerald-700', 'rejected' => 'bg-slate-100 text-slate-500', 'failed' => 'bg-red-50 text-red-700'])
                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $colors[$draft->status] ?? 'bg-slate-100 text-slate-500' }}">{{ ucfirst(str_replace('_', ' ', $draft->status)) }}</span>
                    </td>
                    <td class="px-5 py-3 text-slate-500">{{ $draft->creator?->name ?? '—' }}</td>
                    <td class="px-5 py-3 text-slate-500">{{ $draft->created_at->format('Y-m-d') }}</td>
                    <td class="px-5 py-3 text-end"><a href="{{ route('app.ai-documents.show', $draft) }}" class="text-brand-700 hover:underline">{{ __('Review') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-5 py-8 text-center text-slate-400">{{ __('No documents uploaded yet.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
