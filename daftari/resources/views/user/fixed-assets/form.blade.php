@extends('layouts.app')

@php($editing = $asset->exists)

@section('title', $editing ? __('Edit Fixed Asset') : __('New Fixed Asset'))

@section('content')
<div class="max-w-3xl">
    <div class="flex flex-wrap items-start justify-between gap-3 mb-1">
        <h1 class="text-xl font-bold text-slate-900">{{ $editing ? __('Edit Fixed Asset') : __('New Fixed Asset') }}</h1>
        <a href="{{ route('app.fixed-asset-categories.index') }}" class="text-sm text-brand-700 hover:underline">{{ __('Manage categories') }}</a>
    </div>
    @if ($editing && $asset->linked_bill_item_id)
        <p class="text-sm text-slate-500 mb-6">{{ __('This asset is linked to a Bill, which already posted its acquisition cost — its facts can only be corrected by editing that Bill.') }}</p>
    @elseif ($editing)
        {{-- With depreciation posted, the amber note inside the form explains the correcting entry instead. --}}
        @if ((float) $asset->accumulated_depreciation <= 0)
            <p class="text-sm text-slate-500 mb-6">{{ __('Correcting these facts rebuilds the acquisition journal entry from scratch. Once depreciation has been posted, a correction posts one adjusting entry instead.') }}</p>
        @endif
    @elseif ($asset->linked_bill_item_id)
        <p class="text-sm text-slate-500 mb-6">{{ __('Prefilled from that Bill line — registering it here only adds the depreciation tracking record. It won\'t post a second acquisition entry, since the Bill already posted this cost.') }}</p>
    @else
        <p class="text-sm text-slate-500 mb-6">{{ __('Registering an asset posts its acquisition cost to your ledger and starts straight-line monthly depreciation.') }}</p>
    @endif

    @if ($editing && $asset->linked_bill_item_id)
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <a href="{{ route('app.bills.show', $asset->linkedBillItem->bill_id) }}" class="inline-block rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Open the linked Bill') }}</a>
        </div>
    @else
    <form method="POST" action="{{ $editing ? route('app.fixed-assets.update', $asset) : route('app.fixed-assets.store') }}" class="space-y-6">
        @csrf
        @if ($editing)
            @method('PUT')
            @if ((float) $asset->accumulated_depreciation > 0)
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">{{ __('Depreciation has already been posted for this asset. Saving a corrected cost, salvage value, life or method posts ONE correcting journal dated today (the cost difference plus the depreciation catch-up for the months already run) — past entries are not edited. The acquisition date is locked.') }}</div>
            @endif
        @endif
        @if ($asset->linked_bill_item_id)
            <input type="hidden" name="linked_bill_item_id" value="{{ $asset->linked_bill_item_id }}">
        @endif

        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
            <h2 class="text-sm font-semibold text-slate-900">{{ __('Identification') }}</h2>
            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Asset name') }}</label>
                    <input type="text" name="name" value="{{ old('name', $asset->name) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    @error('name')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Category') }}</label>
                    <select name="fixed_asset_category_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('— No category —') }}</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected((string) old('fixed_asset_category_id', $asset->fixed_asset_category_id) === (string) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                    @error('fixed_asset_category_id')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Serial number') }}</label>
                    <input type="text" name="serial_number" value="{{ old('serial_number', $asset->serial_number) }}" placeholder="{{ __('Optional') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Location / Branch') }}</label>
                    <select name="branch_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('— Not set —') }}</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" @selected((string) old('branch_id', $asset->branch_id) === (string) $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
            <h2 class="text-sm font-semibold text-slate-900">{{ __('Acquisition & Depreciation') }}</h2>
            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Acquisition date') }}</label>
                    <input type="date" name="acquisition_date" value="{{ old('acquisition_date', $asset->acquisition_date) }}" required @readonly($editing && (float) $asset->accumulated_depreciation > 0) class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    @error('acquisition_date')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Acquisition cost') }}</label>
                    <input type="number" step="0.01" min="0.01" name="acquisition_cost" value="{{ old('acquisition_cost', $asset->acquisition_cost) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    @error('acquisition_cost')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Salvage value') }}</label>
                    <input type="number" step="0.01" min="0" name="salvage_value" value="{{ old('salvage_value', $asset->salvage_value ?? 0) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <p class="text-xs text-slate-400 mt-1">{{ __('Estimated resale value at end of useful life.') }}</p>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Useful life (years)') }}</label>
                    <input type="number" step="1" min="1" max="100" name="useful_life_years" value="{{ old('useful_life_years', $asset->useful_life_years) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    @error('useful_life_years')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                </div>
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Depreciation method') }}</label>
                <select name="depreciation_method" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="straight_line" @selected(old('depreciation_method', $asset->depreciation_method ?? 'straight_line') === 'straight_line')>{{ __('Straight-line') }}</option>
                    <option value="declining_balance" @selected(old('depreciation_method', $asset->depreciation_method ?? 'straight_line') === 'declining_balance')>{{ __('Declining balance (200%)') }}</option>
                </select>
                <p class="text-xs text-slate-400 mt-1">{{ __('Straight-line charges an even amount every month. Declining balance charges a fixed 200%-of-straight-line rate against the remaining (not original) value each month — larger charges early, tapering off over the asset\'s life.') }}</p>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
            <h2 class="text-sm font-semibold text-slate-900">{{ __('Ledger accounts') }}</h2>
            <div class="grid sm:grid-cols-2 gap-4">
                @if ($asset->linked_bill_item_id)
                    {{--
                        "i have open the fixed asset bill and when i click
                        register as fixed at it will take me to new asset
                        screen here screen ask to choose financial account
                        for payment but i have already cleared that bill
                        amount through payment voucher" — this field (and
                        whatever it's set to) is never read here: acquire()
                        skips postAcquisitionJournal() entirely once
                        linked_bill_item_id is set, since the Bill already
                        posted both the cost and however it was paid.
                        Showing it as a live choice only invited exactly
                        this confusion.
                    --}}
                    <div class="rounded-lg border border-slate-100 bg-slate-50 px-3 py-2 text-xs text-slate-500">
                        {{ __('How this was paid is already on the linked Bill — nothing more to choose here.') }}
                    </div>
                @else
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Financial account') }}</label>
                        <select name="bank_account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="" @selected(! old('bank_account_id', $asset->bank_account_id))>{{ __('Unpaid (record as payable)') }}</option>
                            @foreach ($bankAccounts as $account)
                                <option value="{{ $account->id }}" @selected(old('bank_account_id', $asset->bank_account_id) == $account->id)>{{ $account->name }}</option>
                            @endforeach
                        </select>
                        <p class="text-xs text-slate-400 mt-1">{{ __('Leave unpaid to settle later with a payment voucher.') }}</p>
                    </div>
                @endif
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Fixed asset GL account') }}</label>
                    <select name="account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Use default Fixed Assets account') }}</option>
                        @foreach ($glAccounts as $account)
                            <option value="{{ $account->id }}" @selected(old('account_id', $asset->account_id) == $account->id)>{{ $account->code }} — {{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
            <h2 class="text-sm font-semibold text-slate-900">{{ __('Notes') }}</h2>
            <textarea name="notes" rows="3" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $asset->notes) }}</textarea>
        </div>

        <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ $editing ? __('Save changes') : __('Register asset') }}</button>
    </form>
    @endif
</div>
@endsection
