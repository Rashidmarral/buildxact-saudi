@extends('layouts.app')

@section('title', $asset->name)

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-xl font-bold text-slate-900">{{ $asset->name }}</h1>
        <p class="text-sm text-slate-500 mt-1">
            {{ $asset->asset_code }}
            @if($asset->categoryLabel()) · {{ $asset->categoryLabel() }} @endif
            @if($asset->serial_number) · {{ __('S/N :number', ['number' => $asset->serial_number]) }} @endif
            @if($asset->branch) · {{ $asset->branch->name }} @endif
        </p>
    </div>
    <div class="flex items-center gap-2">
        @if ($asset->status === 'disposed')
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ __('Disposed') }} {{ $asset->disposed_at?->format('Y-m-d') }}</span>
            <form method="POST" action="{{ route('app.fixed-assets.undispose', $asset) }}" data-confirm="{{ __('Undo this disposal? The asset goes back to active and this reversal is itself logged.') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">{{ __('Undo disposal') }}</button>
            </form>
        @elseif ($asset->isFullyDepreciated())
            <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-medium text-amber-700">{{ __('Fully depreciated') }}</span>
        @else
            <span class="rounded-full bg-green-100 px-3 py-1 text-xs font-medium text-green-700">{{ __('Active') }}</span>
        @endif
        @if ($asset->status === 'active' && ! $asset->linked_bill_item_id)
            <a href="{{ route('app.fixed-assets.edit', $asset) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">{{ __('Edit') }}</a>
        @endif
    </div>
</div>

<div class="grid lg:grid-cols-3 gap-6">
    <div class="lg:col-span-2 space-y-6">
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h2 class="text-sm font-semibold text-slate-900 mb-4">{{ __('Asset details') }}</h2>
            <dl class="grid grid-cols-2 gap-y-3 text-sm">
                @if ($asset->categoryLabel())
                    <dt class="text-slate-500">{{ __('Category') }}</dt>
                    <dd class="text-right font-medium text-slate-900">{{ $asset->categoryLabel() }}</dd>
                @endif

                @if ($asset->serial_number)
                    <dt class="text-slate-500">{{ __('Serial number') }}</dt>
                    <dd class="text-right font-medium text-slate-900">{{ $asset->serial_number }}</dd>
                @endif

                @if ($asset->branch)
                    <dt class="text-slate-500">{{ __('Location / Branch') }}</dt>
                    <dd class="text-right font-medium text-slate-900">{{ $asset->branch->name }}</dd>
                @endif

                <dt class="text-slate-500">{{ __('Acquisition date') }}</dt>
                <dd class="text-right font-medium text-slate-900">{{ $asset->acquisition_date->format('Y-m-d') }}</dd>

                <dt class="text-slate-500">{{ __('Acquisition cost') }}</dt>
                <dd class="text-right font-medium text-slate-900">{{ \App\Support\Money::format($asset->acquisition_cost) }}</dd>

                <dt class="text-slate-500">{{ __('Salvage value') }}</dt>
                <dd class="text-right font-medium text-slate-900">{{ \App\Support\Money::format($asset->salvage_value) }}</dd>

                <dt class="text-slate-500">{{ __('Useful life') }}</dt>
                <dd class="text-right font-medium text-slate-900">{{ __(':years years', ['years' => $asset->useful_life_years]) }}</dd>

                <dt class="text-slate-500">{{ __('Monthly depreciation') }}</dt>
                <dd class="text-right font-medium text-slate-900">{{ \App\Support\Money::format($asset->monthlyDepreciation()) }}</dd>

                <dt class="text-slate-500">{{ __('Accumulated depreciation') }}</dt>
                <dd class="text-right font-medium text-slate-900">{{ \App\Support\Money::format($asset->accumulated_depreciation) }}</dd>

                <dt class="font-semibold text-slate-900 pt-3 border-t border-slate-100 mt-1">{{ __('Net book value') }}</dt>
                <dd class="text-right font-bold text-brand-700 pt-3 border-t border-slate-100 mt-1">{{ \App\Support\Money::format($asset->netBookValue()) }}</dd>
            </dl>
            @if ($asset->notes)
                <div class="mt-5 pt-5 border-t border-slate-100">
                    <p class="text-xs font-medium text-slate-500 mb-1">{{ __('Notes') }}</p>
                    <p class="text-sm text-slate-700 whitespace-pre-line">{{ $asset->notes }}</p>
                </div>
            @endif
        </div>

        <div class="bg-white rounded-xl border border-slate-100">
            <h2 class="text-sm font-semibold text-slate-900 px-6 pt-6 pb-2">{{ __('Depreciation history') }}</h2>
            @if ($depreciationEntries->isEmpty())
                <p class="px-6 py-6 text-sm text-slate-500">{{ __('No depreciation has been posted yet.') }}</p>
            @else
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-slate-500 border-b border-slate-100">
                            <th class="px-6 py-3 font-medium">{{ __('Date') }}</th>
                            <th class="px-6 py-3 font-medium">{{ __('Description') }}</th>
                            <th class="px-6 py-3 font-medium text-right">{{ __('Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($depreciationEntries as $entry)
                            <tr class="border-b border-slate-50 last:border-0">
                                <td class="px-6 py-3 text-slate-500">{{ $entry->entry_date->format('Y-m-d') }}</td>
                                <td class="px-6 py-3">
                                    <a href="{{ route('app.journals.show', $entry) }}" class="text-brand-700 hover:underline">{{ $entry->description }}</a>
                                </td>
                                <td class="px-6 py-3 text-right font-medium text-slate-900">{{ \App\Support\Money::format($entry->lines->sum('debit')) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>

    <div class="space-y-6">
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h2 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Attachments') }}</h2>
            <p class="text-xs text-slate-400 mb-4">{{ __('A photo of the asset, the purchase invoice or receipt, warranty card — whatever is useful to keep with it.') }}</p>

            @if ($asset->attachments->isNotEmpty())
                <ul class="divide-y divide-slate-50 mb-4">
                    @foreach ($asset->attachments as $attachment)
                        <li class="py-2 flex items-center justify-between gap-3">
                            <a href="{{ Storage::url($attachment->path) }}" target="_blank" class="text-sm text-brand-700 hover:underline truncate">{{ $attachment->original_name }}</a>
                            <div class="flex items-center gap-3 shrink-0">
                                <span class="text-xs text-slate-400">{{ $attachment->humanSize() }}</span>
                                <form method="POST" action="{{ route('app.fixed-assets.attachments.destroy', [$asset, $attachment]) }}" data-confirm="{{ __('Remove this attachment?') }}">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="text-xs text-red-600 hover:underline">{{ __('Remove') }}</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif

            <form method="POST" action="{{ route('app.fixed-assets.attachments.store', $asset) }}" enctype="multipart/form-data" class="flex items-center gap-2">
                @csrf
                <input type="file" name="file" required class="flex-1 text-xs">
                <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300 whitespace-nowrap">{{ __('Attach') }}</button>
            </form>
            @error('file')<p class="text-xs text-red-600 mt-2">{{ $message }}</p>@enderror
        </div>

        @if ($asset->status === 'active')
            <div class="bg-white rounded-xl border border-slate-100 p-6">
                <h2 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Transfer to another branch') }}</h2>
                <p class="text-xs text-slate-400 mb-3">{{ __('Moves the asset to another branch and keeps the history below. Entries already posted are not re-allocated.') }}</p>
                @error('transfer')<p class="text-xs text-red-600 mb-2">{{ $message }}</p>@enderror
                <form method="POST" action="{{ route('app.fixed-assets.transfer', $asset) }}" data-confirm="{{ __('Transfer this asset?') }}" class="space-y-3">
                    @csrf
                    <select name="to_branch_id" required class="w-full rounded-lg border border-slate-200 text-sm">
                        <option value="">{{ __('Choose branch…') }}</option>
                        @foreach ($branches as $branch)
                            @if ($branch->id !== $asset->branch_id)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endif
                        @endforeach
                    </select>
                    <input type="date" name="transferred_at" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required class="w-full rounded-lg border border-slate-200 text-sm">
                    <input type="text" name="reason" maxlength="200" placeholder="{{ __('Reason (optional)') }}" class="w-full rounded-lg border border-slate-200 text-sm">
                    <button class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">{{ __('Transfer') }}</button>
                </form>
                @if ($asset->transfers->isNotEmpty())
                    <ul class="mt-4 space-y-1 text-xs text-slate-500">
                        @foreach ($asset->transfers as $t)
                            <li>{{ $t->transferred_at->format('Y-m-d') }} — {{ $t->fromBranch?->name ?? __('No branch') }} → {{ $t->toBranch?->name }}@if ($t->reason) ({{ $t->reason }})@endif</li>
                        @endforeach
                    </ul>
                @endif
            </div>
            <div class="bg-white rounded-xl border border-slate-100 p-6">
                <h2 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Write down (impairment)') }}</h2>
                <p class="text-xs text-slate-400 mb-3">{{ __('Reduce the carrying value for damage or lost value without disposing of the asset. Depreciation continues on what is left.') }}@if ((float) $asset->impairment_total > 0) {{ __('Written down so far: :amount.', ['amount' => \App\Support\Money::format($asset->impairment_total)]) }}@endif</p>
                @error('impairment')<p class="text-xs text-red-600 mb-2">{{ $message }}</p>@enderror
                <form method="POST" action="{{ route('app.fixed-assets.impair', $asset) }}" data-confirm="{{ __('Post this write-down?') }}" class="space-y-3">
                    @csrf
                    <input type="date" name="impairment_date" value="{{ now()->toDateString() }}" required class="w-full rounded-lg border border-slate-200 text-sm">
                    <input type="number" step="0.01" min="0.01" name="impairment_amount" placeholder="{{ __('Write-down amount') }}" required class="w-full rounded-lg border border-slate-200 text-sm">
                    <input type="text" name="impairment_reason" maxlength="200" placeholder="{{ __('Reason (e.g. water damage)') }}" required class="w-full rounded-lg border border-slate-200 text-sm">
                    <button class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">{{ __('Write down') }}</button>
                </form>
            </div>
            <div class="bg-white rounded-xl border border-slate-100 p-6">
                <h2 class="text-sm font-semibold text-slate-900 mb-3">{{ __('Dispose asset') }}</h2>
                <form method="POST" action="{{ route('app.fixed-assets.dispose', $asset) }}" data-confirm="{{ __('Dispose this asset?') }}" class="space-y-3">
                    @csrf
                    <div>
                        <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Disposal date') }}</label>
                        <input type="date" name="disposed_at" value="{{ now()->toDateString() }}" required class="w-full rounded-lg border border-slate-200 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Disposal proceeds') }}</label>
                        <input type="number" step="0.01" min="0" name="disposal_proceeds" value="0" class="w-full rounded-lg border border-slate-200 text-sm">
                        <p class="text-xs text-slate-400 mt-1">{{ __('Amount received from sale/disposal, if any. Gain or loss versus net book value posts automatically.') }}</p>
                    </div>
                    <button type="submit" class="w-full rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-600 hover:bg-red-50">{{ __('Dispose asset') }}</button>
                </form>
            </div>
        @endif
    </div>
</div>

<a href="{{ route('app.fixed-assets.index') }}" class="mt-6 inline-block text-sm font-semibold text-brand-700 hover:underline">{{ __('Back to fixed assets') }}</a>
@endsection
