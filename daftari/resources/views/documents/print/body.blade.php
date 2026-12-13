{{--
    Shared document print/PDF body, used by Invoices, Quotations, Bills and
    Purchase Orders. Callers build a normalized $doc array (see any of those
    show.blade.php files for the exact shape) plus pass $company and
    $template — this partial only renders, it never reaches back into a
    specific Eloquent model, so the same 5 layouts stay pixel-identical no
    matter which document type is printing.
--}}
@php
    $accent = $template->accent_color ?? '#0f766e';
    $totalsColor = $template ? $template->totalsColor() : $accent;
    $showVatColumn = $template->show_vat_column ?? true;
    $layout = $template->layout ?? 'minimal';
    $showLogo = $template->show_logo ?? true;
    $tableHeaderColor = $template->table_header_color ?? null;
    $showUnitLabels = $template->show_unit_labels ?? true;
    $showPartyVatNumber = $template->show_party_vat_number ?? true;
    $showItemDescription = $template->show_item_description ?? true;
    $bankAccounts = $doc['bank_accounts'] ?? (($doc['bank_account'] ?? null) ? collect([$doc['bank_account']]) : collect());

    // Document language mode: 'bilingual' (default) shows English primary
    // text with an Arabic subtext/column; 'english_only' hides every
    // Arabic string; 'arabic_only' shows Arabic as the primary text
    // (falling back to English only where no Arabic value exists).
    $languageMode = $template->language_mode ?? 'bilingual';
    $tableDirection = $template->table_direction ?? 'ltr';
    $showEn = $languageMode !== 'arabic_only';
    $showAr = $languageMode !== 'english_only';

    // Static UI labels ("Description", "Subtotal", ...) always have an
    // Arabic translation in lang/ar.json, so arabic_only/english_only can
    // resolve them directly instead of needing hand-written Arabic in
    // every layout branch. In bilingual mode both languages are combined
    // on one line — this previously always returned English alone outside
    // arabic_only mode, so most of this template's own structural labels
    // (Subtotal, VAT, table headers, ...) silently rendered English-only
    // even on a "bilingual" layout.
    $ldTotal = (float) ($doc['line_discount_total'] ?? 0);
    $discPct = ! empty($doc['discount_percent']) ? ' ('.rtrim(rtrim(number_format($doc['discount_percent'], 2), '0'), '.').'%)' : '';
    $lbl = function (string $key) use ($languageMode) {
        if ($languageMode === 'arabic_only') {
            return \Illuminate\Support\Facades\Lang::get($key, [], 'ar');
        }

        if ($languageMode === 'english_only') {
            return \Illuminate\Support\Facades\Lang::get($key, [], 'en');
        }

        $ar = \Illuminate\Support\Facades\Lang::get($key, [], 'ar');

        return $ar !== $key ? "{$key} / {$ar}" : $key;
    };

    // Name pairs (company/party/item) have a primary line plus an
    // optional Arabic secondary line — this picks the primary text for
    // the current language mode, falling back to English if the record
    // has no Arabic name at all.
    $primary = fn (string $en, ?string $ar = null) => $languageMode === 'arabic_only' && $ar ? $ar : $en;
    $secondary = fn (?string $ar = null) => $showAr && $languageMode !== 'arabic_only' ? $ar : null;
    // $primary()/$secondary() split a name across a main line + a sub
    // line — exactly right where there's room for two lines (the default
    // minimal/bordered/boxed layout's own party block). The single-line
    // label/value rows inside retail_classic's and sage_classic's Seller/
    // Customer address boxes have no second line to put $secondary() in,
    // so a party with a name_ar on file silently printed English-only
    // there even in bilingual mode — this combines both onto that one
    // line instead, the same "English / Arabic" shape $lbl() already
    // gives every static label in those same boxes.
    $bilingualName = fn (string $en, ?string $ar = null) => $ar && $showAr && $languageMode !== 'arabic_only' ? "{$en} / {$ar}" : $primary($en, $ar);
    // See documents.print.pdf's own comment — ZATCA's cbc:IssueTime (and
    // the QR built from it) already carries the real issue time, but no
    // printed layout ever showed it to the buyer.
    $issuedDisplay = \App\Support\PlatformFormat::date($doc['date'])
        .(! empty($doc['issue_time']) ? ' '.\App\Support\PlatformFormat::time($doc['issue_time']) : '');

    // Font family/size/border are deliberately applied once, here, on the
    // whole document's outer wrapper rather than threaded through every
    // layout branch — see InvoiceTemplate's own doc comments for why each
    // one is scoped the way it is (font family is browser-only; font
    // size nudges the base text size rather than rescaling every
    // already page-density-tuned element; border is an outer frame, not
    // per-cell).
    $tplFontFamily = $template?->cssFontFamily();
    $tplFontScale = $template?->fontSizeScale() ?? 1.0;
    $tplBorder = $template?->borderStyleCss();
@endphp

@if ($template?->googleFontFamily())
    <style>@import url('https://fonts.googleapis.com/css2?family={{ $template->googleFontFamily() }}&display=swap');</style>
@endif

<div dir="{{ $tableDirection }}" class="relative" style="font-family: {{ $tplFontFamily }}; font-size: {{ $tplFontScale }}em; @if ($tplBorder) border: {{ $tplBorder }}; padding: 1.25rem; @endif">

@if ($template && $template->watermark_path)
    <img src="{{ Storage::url($template->watermark_path) }}" alt="" class="pointer-events-none select-none absolute inset-0 m-auto max-w-[70%] max-h-[70%] object-contain" style="opacity: {{ ($template->watermark_opacity ?? 10) / 100 }}; z-index: 0;">
@endif

<div class="relative" style="z-index: 1;">

@if ($layout === 'bilingual_classic')
    {{-- "Bilingual Classic": dual-language mirrored header, centered
         bilingual title, boxed info panel, bilingual 6-column VAT table,
         bank + totals footer, notes list, stamp. --}}
    <div class="border-2 rounded-lg p-1 mb-6 h-3" style="border-color: {{ $accent }}"></div>

    @include('documents.print.bilingual-header', ['company' => $company, 'showLogo' => $showLogo])

    <div class="mt-8 pb-4 border-b-2 border-slate-800 text-center">
        <h2 class="text-3xl font-bold text-slate-900">
            @if ($showAr)<span dir="rtl">{{ $doc['type_label_ar'] }}</span> &nbsp; @endif
            @if ($showEn){{ $doc['type_label'] }}@endif
        </h2>
        @include('documents.print.payment-status-badge', ['doc' => $doc, 'primary' => $primary, 'secondary' => $secondary])
    </div>

    <table class="w-full text-sm mt-6 border border-slate-300">
        <tbody>
            <tr class="border-b border-slate-300">
                <td class="w-1/6 px-3 py-2 font-semibold text-slate-700">@if ($showEn){{ $doc['party_label'] }}@else{{ $doc['party_label_ar'] }}@endif</td>
                <td class="px-3 py-2 text-center font-medium text-slate-800">
                    @if ($showEn){{ $doc['party']->name }}@endif
                    @if ($secondary($doc['party']->name_ar ?? null))
                        <span dir="rtl" class="block text-slate-600">{{ $doc['party']->name_ar }}</span>
                    @elseif (!$showEn)
                        {{ $doc['party']->name_ar ?: $doc['party']->name }}
                    @endif
                </td>
                <td class="w-1/6 px-3 py-2 text-end font-semibold text-slate-700" dir="rtl">@if ($showAr){{ $doc['party_label_ar'] }}@endif</td>
            </tr>
            @if ($showPartyVatNumber)
                <tr class="border-b border-slate-300">
                    <td class="px-3 py-2 font-semibold text-slate-700">{{ __('VAT number') }}</td>
                    <td class="px-3 py-2 text-center text-slate-600">{{ $doc['party']->vat_number ?: '—' }}</td>
                    <td class="px-3 py-2 text-end font-semibold text-slate-700" dir="rtl">رقم التسجيل الضريبي</td>
                </tr>
            @endif
            @if (method_exists($doc['party'], 'fullAddress') && $doc['party']->fullAddress())
                <tr class="border-b border-slate-300">
                    <td class="px-3 py-2 font-semibold text-slate-700">{{ __('Address') }}</td>
                    <td class="px-3 py-2 text-center text-slate-600">{{ $doc['party']->fullAddress() }}</td>
                    <td class="px-3 py-2 text-end font-semibold text-slate-700" dir="rtl">العنوان</td>
                </tr>
            @endif
            <tr class="{{ (!empty($doc['date2']) || !empty($doc['payment_method']) || !empty($doc['customer_po'])) ? 'border-b border-slate-300' : '' }}">
                <td class="px-3 py-2 font-semibold text-slate-700">{{ __('Number') }}</td>
                <td class="px-3 py-2 text-center text-slate-600">{{ $doc['number'] }} | {{ $doc['date_label'] }} {{ $issuedDisplay }}</td>
                <td class="px-3 py-2 text-end font-semibold text-slate-700" dir="rtl">رقم | التاريخ</td>
            </tr>
            @if (!empty($doc['date2']))
                <tr class="{{ (!empty($doc['payment_method']) || !empty($doc['customer_po'])) ? 'border-b border-slate-300' : '' }}">
                    <td class="px-3 py-2 font-semibold text-slate-700">{{ $doc['date2_label'] }}</td>
                    <td class="px-3 py-2 text-center text-slate-600">{{ \App\Support\PlatformFormat::date($doc['date2']) }}</td>
                    <td class="px-3 py-2 text-end font-semibold text-slate-700" dir="rtl">{{ $doc['date2_label_ar'] ?? '' }}</td>
                </tr>
            @endif
            @if (!empty($doc['customer_po']))
                <tr class="{{ !empty($doc['payment_method']) ? 'border-b border-slate-300' : '' }}">
                    <td class="px-3 py-2 font-semibold text-slate-700">{{ __('Customer PO') }}</td>
                    <td class="px-3 py-2 text-center text-slate-600">{{ $doc['customer_po'] }}</td>
                    <td class="px-3 py-2 text-end font-semibold text-slate-700" dir="rtl">أمر شراء العميل</td>
                </tr>
            @endif
            @if (!empty($doc['payment_method']))
                <tr>
                    <td class="px-3 py-2 font-semibold text-slate-700">{{ __('Payment method') }}</td>
                    <td class="px-3 py-2 text-center text-slate-600">{{ $doc['payment_method'] }}</td>
                    <td class="px-3 py-2 text-end font-semibold text-slate-700" dir="rtl">طريقة الدفع</td>
                </tr>
            @endif
        </tbody>
    </table>

    <table class="w-full text-sm mt-6">
        <thead>
            <tr class="text-left text-slate-600 border-b-2 border-slate-800" @if ($tableHeaderColor) style="background-color: {{ $tableHeaderColor }}" @endif>
                <th class="py-2 px-3 w-[3%] border-e border-slate-200">#</th>
                <th class="py-2 px-3 border-e border-slate-200">{{ __('Description') }}<br><span class="font-normal text-xs" dir="rtl">الوصف</span></th>
                <th class="py-2 px-3 w-[8%] text-end border-e border-slate-200">{{ __('Qty') }}<br><span class="font-normal text-xs" dir="rtl">الكمية</span></th>
                <th class="py-2 px-3 w-[11%] text-end @if ($showVatColumn) border-e border-slate-200 @endif">{{ __('Price') }}<br><span class="font-normal text-xs" dir="rtl">السعر</span></th>
                @if ($showVatColumn)
                    <th class="py-2 px-3 w-[17%] text-end border-e border-slate-200">{{ __('Taxable amount') }}<br><span class="font-normal text-xs" dir="rtl">المبلغ الخاضع للضريبة</span></th>
                    <th class="py-2 px-3 w-[15%] text-end">{{ __('VAT amount') }}<br><span class="font-normal text-xs" dir="rtl">القيمة المضافة</span></th>
                @endif
                <th class="py-2 px-3 w-[15%] text-end">{{ __('Line amount') }}<br><span class="font-normal text-xs" dir="rtl">المجموع</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc['lines'] as $index => $line)
                <tr class="border-b border-slate-200 align-top">
                    <td class="py-3 px-3 text-slate-500 border-e border-slate-100">{{ $index + 1 }}</td>
                    <td class="py-3 px-3 max-w-xs border-e border-slate-100">
                        <p class="font-semibold text-slate-800">{{ $primary($line->description, $line->name_ar) }}</p>
                        @if ($secondary($line->name_ar))
                            <p class="mt-1 text-xs text-slate-500" dir="rtl">{{ $line->name_ar }}</p>
                        @endif
                        @if ($showItemDescription && !empty($line->item_description))
                            <p class="mt-1 text-xs text-slate-500">{{ $line->item_description }}</p>
                        @endif
                    </td>
                    <td class="py-3 px-3 text-end text-slate-700 border-e border-slate-100">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }} @if ($showUnitLabels)<span class="text-xs text-slate-400">{{ ($line->unit?->symbol ?: $line->unit?->nameFor(app()->getLocale())) ?? $line->item?->unit }}</span>@endif</td>
                    <td class="py-3 px-3 text-end text-slate-700 @if ($showVatColumn) border-e border-slate-100 @endif">@include('documents.print.partials.line-price', ['line' => $line])</td>
                    @if ($showVatColumn)
                        <td class="py-3 px-3 text-end text-slate-700 border-e border-slate-100">{{ number_format($line->quantity * $line->unit_price, 2) }}</td>
                        <td class="py-3 px-3 text-end text-slate-700">{{ number_format($line->vat_amount, 2) }}<br><span class="text-xs text-slate-400">{{ rtrim(rtrim(number_format($line->vat_rate, 2), '0'), '.') }}%</span></td>
                    @endif
                    <td class="py-3 px-3 text-end font-medium text-slate-900">{{ number_format($line->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="mt-6 flex flex-col-reverse gap-6 sm:flex-row sm:justify-between">
        <div class="text-sm text-slate-600">
            @if ($bankAccounts->isNotEmpty())
                @php
                    $ba = $bankAccounts->first();
                @endphp
                <p><span class="font-semibold text-slate-700">{{ __('Bank Name') }}:</span> {{ $ba->bank_name ?: $ba->name }}</p>
                @if ($ba->account_holder_name)<p><span class="font-semibold text-slate-700">{{ __('Account Name') }}:</span> {{ $ba->account_holder_name }}</p>@endif
                @if ($ba->account_number)<p><span class="font-semibold text-slate-700">{{ __('Account Number') }}:</span> {{ $ba->account_number }}</p>@endif
                @if ($ba->iban)<p><span class="font-semibold text-slate-700">{{ __('IBAN') }}:</span> {{ $ba->iban }}</p>@endif
            @endif
        </div>
        <div class="w-full max-w-xs space-y-1.5 text-sm">
            <div class="flex justify-between text-slate-600"><span>{{ __('Subtotal') }} <span class="text-xs text-slate-400" dir="rtl">المجموع الفرعي</span></span><span>{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['subtotal'] + $ldTotal, 2) }}</span></div>
            @if ($ldTotal > 0)
                <div class="flex justify-between text-slate-600"><span>{{ __('Item discounts') }}</span><span>-{{ $doc['currency'] ?? 'SAR' }} {{ number_format($ldTotal, 2) }}</span></div>
            @endif
            @if (($doc['discount_total'] ?? 0) > 0)
                <div class="flex justify-between text-slate-600"><span>{{ __('Discount') }}@if (! empty($doc['discount_percent'])) ({{ rtrim(rtrim(number_format($doc['discount_percent'], 2), '0'), '.') }}%)@endif</span><span>-{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['discount_total'], 2) }}</span></div>
            @endif
            <div class="flex justify-between text-slate-600"><span>{{ __('Total VAT') }} <span class="text-xs text-slate-400" dir="rtl">إجمالي ضريبة القيمة المضافة</span></span><span>{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['vat_total'], 2) }}</span></div>
            <div class="flex justify-between border-t-2 border-slate-800 pt-2 text-base font-bold text-slate-900"><span>{{ __('Total') }} <span class="text-xs font-normal text-slate-400" dir="rtl">المجموع شامل القيمة المضافة</span></span><span>{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['total'], 2) }}</span></div>
            @foreach ($doc['extra_rows'] ?? [] as $row)
                @php
                    $rowColor = match ($row['variant'] ?? null) {
                        'red' => 'font-semibold text-red-600',
                        'green' => 'font-semibold text-emerald-600',
                        default => ($row['emphasis'] ?? false) ? 'font-semibold text-brand-700' : 'text-slate-600',
                    };
                @endphp
                <div class="flex justify-between {{ $rowColor }}"><span>{{ $row['label'] }}</span><span>{{ $row['currency'] ?? ($doc['currency'] ?? 'SAR') }} {{ number_format($row['value'], 2) }}</span></div>
            @endforeach
        </div>
    </div>

    @if (!empty($doc['notes']))
        <div class="mt-8 text-sm">
            <h4 class="font-semibold text-slate-800">{{ __('Notes') }} <span class="text-xs text-slate-400" dir="rtl">ملاحظات</span></h4>
            @include('documents.print.notes-list', ['text' => $doc['notes'], 'accent' => $accent])
        </div>
    @endif

    @if ($template && ($template->notes_en || $template->notes_ar))
        <div class="mt-2 text-sm">
            @include('documents.print.template-notes', ['en' => $template->notes_en, 'ar' => $template->notes_ar, 'primary' => $primary, 'secondary' => $secondary, 'accent' => $accent, 'class' => 'text-slate-500'])
        </div>
    @endif

    @if ($template && ($template->terms_en || $template->terms_ar))
        <div class="mt-4 text-sm">
            <h4 class="font-semibold text-slate-800">{{ __('Terms & Conditions') }} <span class="text-xs text-slate-400" dir="rtl">الشروط والأحكام</span></h4>
            @include('documents.print.template-notes', ['en' => $template->terms_en, 'ar' => $template->terms_ar, 'primary' => $primary, 'secondary' => $secondary, 'accent' => $accent])
        </div>
    @endif

    @if (!empty($doc['qr_code']) || $company->stamp_path)
        <div class="mt-8 flex items-end justify-end gap-8">
            @if (!empty($doc['qr_code']))
                <div class="text-center">
                    <img src="data:image/png;base64,{{ $doc['qr_code'] }}" alt="{{ __('ZATCA QR code') }}" class="mx-auto h-40 w-40" onerror="this.style.display='none'">
                </div>
            @endif
            @if ($company->stamp_path)
                <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ __('Company stamp') }}" class="h-36 w-36 object-contain">
            @endif
        </div>
    @endif

    @include('documents.print.signature')

    <div class="mt-10 border-t border-slate-200 pt-3 text-center text-xs text-slate-400">
        {{ $company->name }} @if ($company->name_ar) — {{ $company->name_ar }} @endif &nbsp;·&nbsp; {{ __('Page 1 of 1') }} &nbsp;·&nbsp; {{ $doc['number'] }}
    </div>

@elseif ($layout === 'custom_letterhead')
    {{-- "Custom Letterhead": an uploaded banner image replaces the logo
         header, simple key-value info rows, a compact item table, amount
         spelled out in words, a sales-executive block, and multi-bank
         details — matching letterhead-style quotations some companies
         already issue. --}}
    @if ($template && $template->letterhead_path)
        <img src="{{ Storage::url($template->letterhead_path) }}" alt="{{ $company->name }}" class="w-full object-contain">
    @else
        {{-- No letterhead image uploaded yet — fall back to the same
             data-driven bilingual header (English left, Arabic right,
             logo centered) rather than requiring an upload. --}}
        @include('documents.print.bilingual-header', ['company' => $company, 'showLogo' => $showLogo])
    @endif

    <h2 class="mt-4 text-center text-base font-bold uppercase tracking-wide text-slate-900">
        @if ($showEn){{ strtoupper($doc['type_label']) }}@endif
        @if ($showAr)<span class="font-normal">/ ({{ $doc['type_label_ar'] }})</span>@endif
    </h2>
    @include('documents.print.payment-status-badge', ['doc' => $doc, 'primary' => $primary, 'secondary' => $secondary])

    <table class="w-full text-sm mt-5">
        <tbody>
            <tr>
                <td class="w-1/4 py-1 font-semibold text-slate-600">{{ $primary($doc['party_label'], $doc['party_label_ar'] ?? null) }}</td>
                <td class="w-1/4 py-1 text-slate-800">
                    {{ $primary($doc['party']->name, $doc['party']->name_ar ?? null) }}
                    @if ($secondary($doc['party']->name_ar ?? null))<span class="block text-xs text-slate-500" dir="rtl">{{ $doc['party']->name_ar }}</span>@endif
                </td>
                <td class="w-1/4 py-1 font-semibold text-slate-600">{{ $lbl('Number') }}</td>
                <td class="py-1 text-slate-800">{{ $doc['number'] }}</td>
            </tr>
            <tr>
                <td class="py-1 font-semibold text-slate-600">{{ $doc['date_label'] }}</td>
                <td class="py-1 text-slate-800">{{ $issuedDisplay }}</td>
                @if (!empty($doc['date2']))
                    <td class="py-1 font-semibold text-slate-600">{{ $doc['date2_label'] }}</td>
                    <td class="py-1 text-slate-800">{{ \App\Support\PlatformFormat::date($doc['date2']) }}</td>
                @endif
            </tr>
            @if (!empty($doc['customer_po']))
                <tr>
                    <td class="py-1 font-semibold text-slate-600">{{ $lbl('Customer PO') }}</td>
                    <td class="py-1 text-slate-800" colspan="3">{{ $doc['customer_po'] }}</td>
                </tr>
            @endif
            @if (!empty($doc['payment_method']))
                <tr>
                    <td class="py-1 font-semibold text-slate-600">{{ $lbl('Payment method') }}</td>
                    <td class="py-1 text-slate-800" colspan="3">{{ $doc['payment_method'] }}</td>
                </tr>
            @endif
            @if (!empty($doc['ref_no']))
                <tr>
                    <td class="py-1 font-semibold text-slate-600">{{ $lbl('Ref No') }}</td>
                    <td class="py-1 text-slate-800">{{ $doc['ref_no'] }}</td>
                </tr>
            @endif
            @if (method_exists($doc['party'], 'fullAddress') && $doc['party']->fullAddress())
                <tr>
                    <td class="py-1 font-semibold text-slate-600">{{ $lbl('Address') }}</td>
                    <td class="py-1 text-slate-800" colspan="3">{{ $doc['party']->fullAddress() }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    <table class="w-full text-sm mt-5 border border-slate-300">
        <thead>
            <tr class="text-left text-slate-700" style="background-color: {{ $tableHeaderColor ?: '#f8fafc' }}">
                <th class="border border-slate-300 px-2 py-1.5 w-10">Sr</th>
                <th class="border border-slate-300 px-2 py-1.5">{{ $lbl('Items') }}</th>
                <th class="border border-slate-300 px-2 py-1.5 text-end w-24">{{ $lbl('Quantity') }}</th>
                <th class="border border-slate-300 px-2 py-1.5 text-end w-24">{{ $lbl('Rate') }}</th>
                <th class="border border-slate-300 px-2 py-1.5 text-end w-28">{{ $lbl('Amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc['lines'] as $index => $line)
                <tr>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-slate-500">{{ $index + 1 }}</td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-slate-800">
                        {{ $primary($line->description, $line->name_ar) }}
                        @if ($secondary($line->name_ar))<span class="block text-xs text-slate-500" dir="rtl">{{ $line->name_ar }}</span>@endif
                        @if ($showItemDescription && !empty($line->item_description))<span class="block mt-1 text-xs text-slate-500">{{ $line->item_description }}</span>@endif
                    </td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-end text-slate-700">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }} @if ($showUnitLabels){{ ($line->unit?->symbol ?: $line->unit?->nameFor(app()->getLocale())) ?? $line->item?->unit }}@endif</td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-end text-slate-700">@include('documents.print.partials.line-price', ['line' => $line])</td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-end font-medium text-slate-900">{{ number_format($line->quantity * $line->unit_price, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="mt-4 flex flex-col-reverse gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="max-w-sm text-sm">
            <p class="font-semibold text-slate-700">{{ $lbl('In Words') }}</p>
            <p class="text-slate-600">{{ $languageMode === 'arabic_only' ? \App\Support\NumberToWords::arabicRiyals($doc['total']) : \App\Support\NumberToWords::sar($doc['total'], 'SAR') }}</p>
        </div>
        <div class="w-full max-w-xs space-y-1 text-sm">
            @if ($ldTotal > 0)
                <div class="flex justify-between"><span class="text-slate-600">{{ $lbl('Subtotal') }}</span><span>{{ number_format($doc['subtotal'] + $ldTotal, 2) }}</span></div>
                <div class="flex justify-between"><span class="text-slate-600">{{ $lbl('Item discounts') }}</span><span>-{{ number_format($ldTotal, 2) }}</span></div>
            @endif
            @if (($doc['discount_total'] ?? 0) > 0)
                <div class="flex justify-between"><span class="text-slate-600">{{ $lbl('Discount') }}{{ $discPct }}</span><span>-{{ number_format($doc['discount_total'], 2) }}</span></div>
            @endif
            <div class="flex justify-between"><span class="font-semibold text-slate-700">{{ $lbl('Total') }}</span><span>{{ number_format($doc['subtotal'] - ($doc['discount_total'] ?? 0), 2) }}</span></div>
            <div class="flex justify-between"><span class="font-semibold text-slate-700">{{ $lbl('Total Tax') }}</span><span>{{ number_format($doc['vat_total'], 2) }}</span></div>
            <div class="flex justify-between text-base font-bold text-slate-900"><span>{{ $lbl('Grand Total') }}</span><span>{{ number_format($doc['total'], 2) }}</span></div>
            @foreach ($doc['extra_rows'] ?? [] as $row)
                <div class="flex justify-between {{ $row['emphasis'] ?? false ? 'font-semibold text-brand-700' : 'text-slate-600' }}"><span>{{ $row['label'] }}</span><span>{{ number_format($row['value'], 2) }}</span></div>
            @endforeach
        </div>
    </div>

    @if (!empty($doc['salesperson']))
        <div class="mt-6 text-sm">
            <p class="font-semibold text-slate-800">{{ $lbl('Sales Executive') }}</p>
            <p class="text-slate-600">{{ $doc['salesperson']->name }}</p>
            @if ($doc['salesperson']->phone)<p class="text-slate-600">{{ $lbl('Contact No') }}: {{ $doc['salesperson']->phone }}</p>@endif
        </div>
    @endif

    @if ($bankAccounts->isNotEmpty())
        <div class="mt-4 text-sm">
            <p class="font-semibold text-slate-800">{{ $lbl('Bank Account Details') }} :</p>
            @foreach ($bankAccounts as $ba)
                <p class="text-slate-600">{{ $lbl('Bank Name') }}: {{ $ba->bank_name ?: $ba->name }} &nbsp; {{ $lbl('IBAN') }}: {{ $ba->iban }} &nbsp; {{ $lbl('A/C #') }}: {{ $ba->account_number }}</p>
            @endforeach
        </div>
    @endif

    @if (!empty($doc['notes']))
        <div class="mt-6 text-sm">
            @include('documents.print.notes-list', ['text' => $doc['notes'], 'accent' => $accent])
        </div>
    @endif

    @if ($template && ($template->notes_en || $template->notes_ar))
        <div class="mt-2 text-sm">
            @include('documents.print.template-notes', ['en' => $template->notes_en, 'ar' => $template->notes_ar, 'primary' => $primary, 'secondary' => $secondary, 'accent' => $accent, 'class' => 'text-slate-500'])
        </div>
    @endif

    @if ($template && ($template->terms_en || $template->terms_ar))
        <div class="mt-4 text-sm">
            <p class="font-semibold text-slate-800">{{ $lbl('Terms & Conditions') }}</p>
            @include('documents.print.template-notes', ['en' => $template->terms_en, 'ar' => $template->terms_ar, 'primary' => $primary, 'secondary' => $secondary, 'accent' => $accent])
        </div>
    @endif

    @if (!empty($doc['qr_code']) || $company->stamp_path)
        <div class="mt-8 flex items-end justify-end gap-8">
            @if (!empty($doc['qr_code']))
                <div class="text-center">
                    <img src="data:image/png;base64,{{ $doc['qr_code'] }}" alt="{{ $lbl('ZATCA QR code') }}" class="mx-auto h-40 w-40" onerror="this.style.display='none'">
                </div>
            @endif
            @if ($company->stamp_path)
                <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ $lbl('Company stamp') }}" class="h-32 w-32 object-contain">
            @endif
        </div>
    @endif

    @include('documents.print.signature')

    <div class="mt-10 text-center text-xs text-slate-400">{{ $lbl('Page 1 of 1') }}</div>

@elseif ($layout === 'quotation_offer')
    {{-- Modeled 1:1 on a real construction-industry price quotation a
         user shared as a reference — see the mPDF version of this same
         branch in documents/print/pdf.blade.php for the full design
         rationale (this is its browser-rendered twin: same content and
         structure, Tailwind flex/grid instead of mPDF tables). --}}
    @php
        $isArOnly = $languageMode === 'arabic_only';
        $hijriDate = \App\Support\HijriDate::format($doc['date']);
        $qoSignerLabel = $isArOnly
            ? ($template->signature_label_ar ?: 'المفوض بالتوقيع')
            : ($template->signature_label_en ?: 'Authorized Signatory').($showAr ? (' / '.($template->signature_label_ar ?: 'المفوض بالتوقيع')) : '');
        $qoNotesLines = ! empty($doc['notes'])
            ? array_values(array_filter(preg_split('/\r\n|\r|\n/', trim($doc['notes'])), fn ($l) => trim($l) !== ''))
            : [];
        $qoAlign = $isArOnly ? 'text-right' : 'text-left';
        $qoShowGreeting = $template->show_greeting ?? true;
        $qoCustomGreetingEn = trim((string) ($template->greeting_en ?? ''));
        $qoCustomGreetingAr = trim((string) ($template->greeting_ar ?? ''));
        $qoHasCustomGreeting = $qoCustomGreetingEn !== '' || $qoCustomGreetingAr !== '';
    @endphp

    <div class="flex items-start justify-between gap-4">
        <div class="w-1/4">
            @if ($showLogo && $company->logo_path)
                <img src="{{ Storage::url($company->logo_path) }}" alt="{{ $company->name }}" class="h-16 w-auto object-contain">
            @endif
        </div>
        <div class="w-1/2 pt-2 text-center text-lg font-bold text-slate-900">
            @if ($isArOnly)
                {{ $doc['type_label_ar'] ?? $doc['type_label'] }}
            @else
                {{ $doc['type_label'] }}@if ($showAr && !empty($doc['type_label_ar'])) / {{ $doc['type_label_ar'] }}@endif
            @endif
        </div>
        <div class="w-1/4 text-right text-xs text-slate-700 space-y-0.5">
            <div>{{ $lbl('No.') }} : {{ $doc['number'] }}</div>
            <div>{{ $lbl('Date') }} : {{ $issuedDisplay }}</div>
            @if ($hijriDate)<div>{{ $lbl('Date') }} : {{ $hijriDate }}</div>@endif
            @if (!empty($doc['date2']))<div>{{ $doc['date2_label'] }}@if ($showAr && !empty($doc['date2_label_ar'])) / {{ $doc['date2_label_ar'] }}@endif : {{ \App\Support\PlatformFormat::date($doc['date2']) }}</div>@endif
            @if (!empty($doc['customer_po']))<div>{{ $lbl('Customer PO') }} : {{ $doc['customer_po'] }}</div>@endif
            @if ($company->cr_number)<div>{{ $lbl('C.R.') }} : {{ $company->cr_number }}</div>@endif
        </div>
    </div>
    <div class="mt-1.5 h-0.5 bg-slate-900"></div>

    <div class="mt-5 {{ $qoAlign }} text-sm space-y-1">
        <p class="font-bold">
            @if ($isArOnly)
                السادة/ {{ $doc['party']->name_ar ?: $doc['party']->name }} المحترمين
            @else
                {{ $doc['party_label'] }}@if ($showAr && !empty($doc['party_label_ar'])) / {{ $doc['party_label_ar'] }}@endif: {{ $doc['party']->name }}@if ($showAr && !empty($doc['party']->name_ar)) / {{ $doc['party']->name_ar }}@endif
            @endif
        </p>
        @if ($qoShowGreeting)
            <p>
                @if ($qoHasCustomGreeting)
                    @if ($isArOnly)
                        {{ $qoCustomGreetingAr ?: $qoCustomGreetingEn }}
                    @else
                        {{ $qoCustomGreetingEn ?: $qoCustomGreetingAr }}@if ($showAr && $qoCustomGreetingEn !== '' && $qoCustomGreetingAr !== '') / {{ $qoCustomGreetingAr }}@endif
                    @endif
                @else
                    {{ $isArOnly ? 'السلام عليكم ورحمة الله وبركاته،' : 'Dear Sirs,' }}@if (!$isArOnly && $showAr) / السلام عليكم ورحمة الله وبركاته،@endif
                @endif
            </p>
            @unless ($qoHasCustomGreeting)
                <p class="font-semibold">
                    @if ($isArOnly)
                        يسرنا نحن {{ $company->name_ar ?: $company->name }} أن نقدم لكم {{ $doc['type_label_ar'] ?? 'عرض السعر' }} التالي وفق البنود التالية:
                    @else
                        We, {{ $company->name }}, are pleased to submit the following {{ \Illuminate\Support\Str::lower($doc['type_label']) }} in accordance with the items below:
                        @if ($showAr)
                            <span class="block" dir="rtl">يسرنا نحن {{ $company->name_ar ?: $company->name }} أن نقدم لكم {{ $doc['type_label_ar'] ?? 'عرض السعر' }} التالي وفق البنود التالية:</span>
                        @endif
                    @endif
                </p>
            @endunless
        @endif
    </div>

    <table class="w-full text-sm mt-5 border border-slate-300">
        <thead>
            <tr class="text-slate-700" style="background-color: {{ $tableHeaderColor ?: '#f8fafc' }}">
                <th class="border border-slate-300 px-2 py-1.5 w-10">{{ $isArOnly ? 'البند' : '#' }}@if (!$isArOnly && $showAr) / البند@endif</th>
                <th class="border border-slate-300 px-2 py-1.5 {{ $qoAlign }}">{{ $lbl('Description') }}</th>
                <th class="border border-slate-300 px-2 py-1.5 text-end w-20">{{ $lbl('Unit') }}</th>
                <th class="border border-slate-300 px-2 py-1.5 text-end w-20">{{ $lbl('Qty') }}</th>
                <th class="border border-slate-300 px-2 py-1.5 text-end w-24">{{ $lbl('Unit price') }}</th>
                <th class="border border-slate-300 px-2 py-1.5 text-end w-28">{{ $lbl('Total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc['lines'] as $index => $line)
                <tr>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-slate-500">{{ $index + 1 }}</td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-slate-800 {{ $qoAlign }}">
                        {{ $primary($line->description, $line->name_ar) }}
                        @if ($secondary($line->name_ar))<span class="block text-xs text-slate-500" dir="rtl">{{ $line->name_ar }}</span>@endif
                    </td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-end text-slate-700">{{ ($line->unit?->symbol ?: $line->unit?->nameFor(app()->getLocale())) ?? $line->item?->unit ?? '—' }}</td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-end text-slate-700">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }}</td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-end text-slate-700">@include('documents.print.partials.line-price', ['line' => $line])</td>
                    <td class="border border-slate-300 px-2 py-1.5 align-top text-end font-medium text-slate-900">{{ number_format($line->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            @if ($ldTotal > 0)
                <tr>
                    <td colspan="4" class="border border-slate-300 px-2 py-1.5 {{ $qoAlign }}">{{ $lbl('Subtotal') }}</td>
                    <td colspan="2" class="border border-slate-300 px-2 py-1.5 text-end">{{ number_format($doc['subtotal'] + $ldTotal, 2) }}</td>
                </tr>
                <tr>
                    <td colspan="4" class="border border-slate-300 px-2 py-1.5 {{ $qoAlign }}">{{ $lbl('Item discounts') }}</td>
                    <td colspan="2" class="border border-slate-300 px-2 py-1.5 text-end">-{{ number_format($ldTotal, 2) }}</td>
                </tr>
            @endif
            <tr>
                <td colspan="4" class="border border-slate-300 px-2 py-1.5 font-semibold {{ $qoAlign }}">{{ $lbl('Total excluding VAT') }}</td>
                <td colspan="2" class="border border-slate-300 px-2 py-1.5 text-end">{{ number_format($doc['subtotal'] - ($doc['discount_total'] ?? 0), 2) }}</td>
            </tr>
            @if (($doc['discount_total'] ?? 0) > 0)
                <tr>
                    <td colspan="4" class="border border-slate-300 px-2 py-1.5 {{ $qoAlign }}">{{ $lbl('Discount') }}{{ $discPct }}</td>
                    <td colspan="2" class="border border-slate-300 px-2 py-1.5 text-end">-{{ number_format($doc['discount_total'], 2) }}</td>
                </tr>
            @endif
            <tr>
                <td colspan="4" class="border border-slate-300 px-2 py-1.5 {{ $qoAlign }}">{{ $lbl('VAT') }}</td>
                <td colspan="2" class="border border-slate-300 px-2 py-1.5 text-end">{{ number_format($doc['vat_total'], 2) }}</td>
            </tr>
            <tr class="bg-slate-50">
                <td colspan="4" class="border border-slate-300 px-2 py-1.5 font-bold {{ $qoAlign }}">{{ $lbl('Total including VAT') }}</td>
                <td colspan="2" class="border border-slate-300 px-2 py-1.5 text-end font-bold">{{ number_format($doc['total'], 2) }}</td>
            </tr>
            @foreach ($doc['extra_rows'] ?? [] as $row)
                @php
                    $rowColor = match ($row['variant'] ?? null) {
                        'red' => 'text-red-600',
                        'green' => 'text-emerald-600',
                        default => '',
                    };
                @endphp
                <tr>
                    <td colspan="4" class="border border-slate-300 px-2 py-1.5 font-semibold {{ $qoAlign }} {{ $rowColor }}">{{ $row['label'] }}</td>
                    <td colspan="2" class="border border-slate-300 px-2 py-1.5 text-end font-semibold {{ $rowColor }}">{{ $row['currency'] ?? ($doc['currency'] ?? 'SAR') }} {{ number_format($row['value'], 2) }}</td>
                </tr>
            @endforeach
        </tfoot>
    </table>

    @if (count($qoNotesLines) > 0)
        <div class="mt-5 text-sm {{ $qoAlign }}">
            <p class="font-bold">{{ $lbl('Payment Terms') }}</p>
            <ol class="mt-1 space-y-0.5 {{ $isArOnly ? 'list-inside' : 'list-decimal list-inside' }}">
                @foreach ($qoNotesLines as $i => $line)
                    <li>{{ $isArOnly ? ($i + 1) . '. ' . $line : $line }}</li>
                @endforeach
            </ol>
        </div>
    @endif

    <p class="mt-8 text-sm {{ $qoAlign }}">{{ $isArOnly ? 'وتفضلوا بقبول فائق الاحترام،،،' : 'Yours faithfully,' }}@if (!$isArOnly && $showAr) / وتفضلوا بقبول فائق الاحترام،،،@endif</p>
    <div class="mt-2 {{ $qoAlign }}">
        @if ($company->stamp_path)
            <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ $lbl('Company stamp') }}" class="h-24 w-24 object-contain">
        @endif
        <p class="mt-1 font-bold text-slate-800">{{ $qoSignerLabel }}</p>
        @if ($company->phone)<p class="text-slate-500">{{ $company->phone }}</p>@endif
    </div>

    <div class="mt-10 border-t border-slate-200 pt-3 text-center text-xs text-slate-400">
        @if ($company->address || $company->city)
            <p>{{ $company->address }}{{ $company->address && $company->city ? ' - ' : '' }}{{ $company->city }}</p>
        @endif
        <p>
            Kingdom of Saudi Arabia — <span dir="rtl">المملكة العربية السعودية</span>
            @if ($company->phone) &nbsp;·&nbsp; Phone: {{ $company->phone }} @endif
        </p>
    </div>

@elseif ($layout === 'sage_classic')
    {{-- "Sage Classic": modeled on a real Sage-generated tax invoice —
         logo with the QR beneath it top-left, a plain Invoice Number/
         Date/Payment Type/Customer Acc. box top-right, a centered
         bilingual title, green-accented Seller:/Buyer: blocks (each
         carrying the full national-address breakdown), a bilingual
         items table, a right-aligned totals block, the total spelled
         out in words, and the company stamp bottom-center. --}}
    <div class="flex items-start justify-between gap-6">
        <div>
            @if ($showLogo && $company->logo_path)
                <img src="{{ Storage::url($company->logo_path) }}" alt="{{ $company->name }}" class="h-16 object-contain">
            @endif
            @if (!empty($doc['qr_code']))
                <img src="data:image/png;base64,{{ $doc['qr_code'] }}" alt="{{ __('ZATCA QR code') }}" class="mt-2 h-36 w-36">
            @endif
        </div>
        <table class="text-sm border border-slate-300" style="min-width: 280px;">
            <tbody>
                <tr class="border-b border-slate-300">
                    <td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Invoice Number') }}</td>
                    <td class="px-3 py-1.5 text-end text-slate-800">{{ $doc['number'] }}</td>
                </tr>
                <tr class="border-b border-slate-300">
                    <td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Invoice Date') }}</td>
                    <td class="px-3 py-1.5 text-end text-slate-800">{{ $issuedDisplay }}</td>
                </tr>
                @if (!empty($doc['customer_po']))
                    <tr class="border-b border-slate-300">
                        <td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Customer PO') }}</td>
                        <td class="px-3 py-1.5 text-end text-slate-800">{{ $doc['customer_po'] }}</td>
                    </tr>
                @endif
                @if (!empty($doc['payment_method']))
                    <tr class="border-b border-slate-300">
                        <td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Payment Type') }}</td>
                        <td class="px-3 py-1.5 text-end text-slate-800">{{ $doc['payment_method'] }}</td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    <div class="mt-6 pb-3 border-b-2 border-slate-800 text-center">
        <h2 class="text-xl font-bold text-slate-900">
            @if ($showAr){{ $doc['type_label_ar'] }}@endif
            @if ($showEn && $showAr) &nbsp;/&nbsp; @endif
            @if ($showEn){{ $doc['type_label'] }}@endif
        </h2>
    </div>
    @include('documents.print.payment-status-badge', ['doc' => $doc, 'primary' => $primary, 'secondary' => $secondary])

    @php
        $sellerRows = [
            ['label' => $lbl('Seller Name'), 'value' => $bilingualName($company->name, $company->name_ar)],
            ['label' => $lbl('Vat Number'), 'value' => $company->vat_number],
            ['label' => $lbl('CR Number'), 'value' => $company->cr_number],
            ['label' => $lbl('Building No'), 'value' => $company->building_number],
            ['label' => $lbl('Street Name'), 'value' => $company->street_name],
            ['label' => $lbl('District'), 'value' => $company->district],
            ['label' => $lbl('Postal Code'), 'value' => $company->postal_code],
            ['label' => $lbl('City'), 'value' => $company->city],
        ];
        $buyerRows = [
            ['label' => $lbl('Customer Name'), 'value' => $bilingualName($doc['party']->name, $doc['party']->name_ar ?? null)],
            ['label' => $lbl('Vat Number'), 'value' => $doc['party']->vat_number ?? null],
            ['label' => $lbl('Buyer C.R. No'), 'value' => $doc['party']->cr_number ?? null],
            ['label' => $lbl('Building No'), 'value' => $doc['party']->building_number ?? null],
            ['label' => $lbl('Street Name'), 'value' => $doc['party']->street_name ?? null],
            ['label' => $lbl('District'), 'value' => $doc['party']->district ?? null],
            ['label' => $lbl('Postal Code'), 'value' => $doc['party']->postal_code ?? null],
            ['label' => $lbl('City'), 'value' => $doc['party']->city ?? null],
        ];
    @endphp
    <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2">
        @include('documents.print.address-block', ['title' => $lbl('Seller').':', 'titleClass' => 'bg-emerald-600 text-white', 'rows' => $sellerRows])
        @include('documents.print.address-block', ['title' => $lbl('Buyer').':', 'titleClass' => 'bg-emerald-600 text-white', 'rows' => $buyerRows])
    </div>

    <table class="w-full text-sm mt-6 border border-slate-300">
        <thead>
            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                <th class="py-2 px-2 border-e border-slate-300">{{ $lbl('Sno') }}</th>
                <th class="py-2 px-2 border-e border-slate-300">{{ $lbl('Item Code') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-start">{{ $lbl('Item Name') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Qty') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Price') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Amount') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Disc Amt') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Tax Percent') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Tax Amt') }}</th>
                <th class="py-2 px-2 text-end">{{ $lbl('Total With Tax') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc['lines'] as $index => $line)
                <tr class="border-b border-slate-200">
                    <td class="py-2 px-2 border-e border-slate-100 text-center">{{ $index + 1 }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-center">{{ $line->item?->sku ?: '—' }}</td>
                    <td class="py-2 px-2 border-e border-slate-100">{{ $primary($line->description, $line->name_ar) }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">@include('documents.print.partials.line-price', ['line' => $line])</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ number_format($line->quantity * $line->unit_price, 2) }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">0.00</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ rtrim(rtrim(number_format($line->vat_rate, 2), '0'), '.') }}%</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ number_format($line->vat_amount, 2) }}</td>
                    <td class="py-2 px-2 text-end font-semibold">{{ number_format($line->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="mt-6 flex justify-end">
        <table class="text-sm" style="min-width: 320px;">
            <tbody>
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Total (Excluding VAT)') }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['subtotal'] + $ldTotal, 2) }}</td></tr>
                @if ($ldTotal > 0)
                    <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Item discounts') }}</td><td class="py-1 text-end font-medium">-{{ $doc['currency'] ?? 'SAR' }} {{ number_format($ldTotal, 2) }}</td></tr>
                @endif
                @if (($doc['discount_total'] ?? 0) > 0)
                    <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Discount') }}{{ $discPct }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['discount_total'], 2) }}</td></tr>
                @endif
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Total Taxable Amount (Excluding VAT)') }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['subtotal'] - ($doc['discount_total'] ?? 0), 2) }}</td></tr>
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Total VAT 15%') }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['vat_total'], 2) }}</td></tr>
                <tr class="border-t-2 border-slate-800"><td class="py-1.5 pe-6 font-bold text-slate-900">{{ $lbl('Total Amount Due') }}</td><td class="py-1.5 text-end font-bold text-slate-900">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['total'], 2) }}</td></tr>
                @foreach ($doc['extra_rows'] ?? [] as $row)
                    @php
                        $rowColor = match ($row['variant'] ?? null) {
                            'red' => 'font-semibold text-red-600',
                            'green' => 'font-semibold text-emerald-600',
                            default => ($row['emphasis'] ?? false) ? 'font-semibold text-brand-700' : 'text-slate-600',
                        };
                    @endphp
                    <tr><td class="py-1 pe-6 {{ $rowColor }}">{{ $row['label'] }}</td><td class="py-1 text-end {{ $rowColor }}">{{ $row['currency'] ?? ($doc['currency'] ?? 'SAR') }} {{ number_format($row['value'], 2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mt-4 text-sm text-slate-600">
        <span class="font-semibold text-slate-700">{{ $lbl('Amount in Words') }}:</span>
        {{ $languageMode === 'arabic_only' ? \App\Support\NumberToWords::arabicRiyals($doc['total']) : \App\Support\NumberToWords::sar($doc['total'], 'SAR') }}
    </div>

    @if (!empty($doc['notes']))
        <div class="mt-4 text-sm">
            <h4 class="font-semibold text-slate-800">{{ $lbl('Notes') }}</h4>
            @include('documents.print.notes-list', ['text' => $doc['notes'], 'accent' => $accent])
        </div>
    @endif

    @if ($company->stamp_path)
        <div class="mt-8 flex justify-center">
            <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ __('Company stamp') }}" class="h-32 w-32 object-contain">
        </div>
    @endif

    @include('documents.print.signature')

    <div class="mt-6 text-center text-xs text-slate-400">
        {{ $company->name }} @if ($company->name_ar) — {{ $company->name_ar }} @endif &nbsp;·&nbsp; {{ __('Page 1 of 1') }} &nbsp;·&nbsp; {{ $doc['number'] }}
    </div>

@elseif ($layout === 'retail_classic')
    {{-- "Retail Classic": modeled on a real retail/POS-generated tax
         invoice — the source document is itself landscape with rotated
         column headers; this reflows the same fields into portrait A4.
         Company header (reuses the same data-driven bilingual header as
         "Bilingual Classic"), a compact info strip (Invoice Ser./Date/
         Date of Supply/Ref No/Payment Method) beside the QR, a
         blue-bordered Seller box and Customer box (each with the full
         national-address breakdown), an items table that also carries a
         per-line ZATCA tax category code, a VAT Summary sub-table
         grouped by that code, and a totals block. --}}
    @include('documents.print.bilingual-header', ['company' => $company, 'showLogo' => $showLogo])

    <div class="mt-6 pb-3 border-b-2 border-slate-800 text-center">
        <h2 class="text-2xl font-bold text-slate-900">
            @if ($showAr)<span dir="rtl">{{ $doc['type_label_ar'] }}</span>&nbsp;/&nbsp;@endif
            @if ($showEn){{ $doc['type_label'] }}@endif
        </h2>
    </div>
    @include('documents.print.payment-status-badge', ['doc' => $doc, 'primary' => $primary, 'secondary' => $secondary])

    <div class="mt-4 flex items-start justify-between gap-4">
        <table class="text-sm border border-slate-300" style="min-width: 260px;">
            <tbody>
                <tr class="border-b border-slate-200"><td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Invoice Ser.') }}</td><td class="px-3 py-1.5 text-end">{{ $doc['number'] }}</td></tr>
                <tr class="border-b border-slate-200"><td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Invoice Date') }}</td><td class="px-3 py-1.5 text-end">{{ $issuedDisplay }}</td></tr>
                <tr class="border-b border-slate-200"><td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Date Of Supply') }}</td><td class="px-3 py-1.5 text-end">{{ \App\Support\PlatformFormat::date($doc['date']) }}</td></tr>
                @if (!empty($doc['customer_po']))
                    <tr class="border-b border-slate-200"><td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Customer PO') }}</td><td class="px-3 py-1.5 text-end">{{ $doc['customer_po'] }}</td></tr>
                @endif
                @if (!empty($doc['payment_method']))
                    <tr><td class="px-3 py-1.5 font-semibold text-slate-600 bg-slate-50">{{ $lbl('Payment Mthd') }}</td><td class="px-3 py-1.5 text-end">{{ $doc['payment_method'] }}</td></tr>
                @endif
            </tbody>
        </table>
        @if (!empty($doc['qr_code']))
            <img src="data:image/png;base64,{{ $doc['qr_code'] }}" alt="{{ __('ZATCA QR code') }}" class="h-32 w-32 shrink-0">
        @endif
    </div>

    @php
        $retailSellerRows = [
            ['label' => $lbl('Tax Code'), 'value' => $company->vat_number],
            ['label' => $lbl('R.C'), 'value' => $company->cr_number],
            ['label' => $lbl('Building'), 'value' => $company->building_number],
            ['label' => $lbl('Street'), 'value' => $company->street_name],
            ['label' => $lbl('Area'), 'value' => $company->district],
            ['label' => $lbl('Add No'), 'value' => $company->additional_number ?? null],
            ['label' => $lbl('Country'), 'value' => $primary('Kingdom of Saudi Arabia', 'المملكة العربية السعودية')],
            ['label' => $lbl('City'), 'value' => $company->city],
        ];
        $retailCustomerRows = [
            ['label' => $lbl('Customer'), 'value' => $bilingualName($doc['party']->name, $doc['party']->name_ar ?? null)],
            ['label' => $lbl('Tax Code'), 'value' => $doc['party']->vat_number ?? null],
            ['label' => $lbl('R.C'), 'value' => $doc['party']->cr_number ?? null],
            ['label' => $lbl('Building'), 'value' => $doc['party']->building_number ?? null],
            ['label' => $lbl('Street'), 'value' => $doc['party']->street_name ?? null],
            ['label' => $lbl('Area'), 'value' => $doc['party']->district ?? null],
            ['label' => $lbl('Country'), 'value' => $primary('Kingdom of Saudi Arabia', 'المملكة العربية السعودية')],
            ['label' => $lbl('City'), 'value' => $doc['party']->city ?? null],
        ];
        $retailTaxCode = fn ($item) => match ($item->taxRate?->type ?? null) {
            'exempt' => 'E', 'zero_rated' => 'Z', 'not_subject' => 'O', 'standard' => 'S',
            default => (float) $item->vat_rate > 0 ? 'S' : 'Z',
        };
        $vatGroups = [];
        foreach ($doc['lines'] as $line) {
            $rate = number_format((float) $line->vat_rate, 2);
            $code = $retailTaxCode($line);
            $key = $code.'|'.$rate;
            $vatGroups[$key]['code'] = $code;
            $vatGroups[$key]['rate'] = $rate;
            $vatGroups[$key]['taxable'] = ($vatGroups[$key]['taxable'] ?? 0) + ($line->quantity * $line->unit_price);
            $vatGroups[$key]['tax'] = ($vatGroups[$key]['tax'] ?? 0) + (float) $line->vat_amount;
        }
    @endphp
    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
        @include('documents.print.address-block', ['title' => $lbl('Seller'), 'titleClass' => 'bg-blue-700 text-white', 'boxClass' => 'border-2 border-blue-700', 'rows' => $retailSellerRows])
        @include('documents.print.address-block', ['title' => $lbl('Customer'), 'titleClass' => 'bg-blue-700 text-white', 'boxClass' => 'border-2 border-blue-700', 'rows' => $retailCustomerRows])
    </div>

    <table class="w-full text-sm mt-6 border border-slate-300">
        <thead>
            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                <th class="py-2 px-2 border-e border-slate-300">#</th>
                <th class="py-2 px-2 border-e border-slate-300 text-start">{{ $lbl('Item Name') }}</th>
                <th class="py-2 px-2 border-e border-slate-300">{{ $lbl('Item ID') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Unit') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Quantity') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Unit Price') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Disc.') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Taxable Amount') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Tax Rate') }}</th>
                <th class="py-2 px-2 border-e border-slate-300">{{ $lbl('Tax Code') }}</th>
                <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Tax Amount') }}</th>
                <th class="py-2 px-2 text-end">{{ $lbl('Item Subtotal Including VAT') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc['lines'] as $index => $line)
                <tr class="border-b border-slate-200">
                    <td class="py-2 px-2 border-e border-slate-100 text-center">{{ $index + 1 }}</td>
                    <td class="py-2 px-2 border-e border-slate-100">
                        {{ $primary($line->description, $line->name_ar) }}
                        @if (!empty($line->item_description))<span class="block text-xs text-slate-500">{{ $line->item_description }}</span>@endif
                    </td>
                    <td class="py-2 px-2 border-e border-slate-100 text-center">{{ $line->item?->sku ?: '—' }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ ($line->unit?->symbol ?: $line->unit?->nameFor(app()->getLocale())) ?? $line->item?->unit ?? '—' }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">@include('documents.print.partials.line-price', ['line' => $line])</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">0.00</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ number_format($line->quantity * $line->unit_price, 2) }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ rtrim(rtrim(number_format($line->vat_rate, 2), '0'), '.') }}%</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-center">{{ $retailTaxCode($line) }}</td>
                    <td class="py-2 px-2 border-e border-slate-100 text-end">{{ number_format($line->vat_amount, 2) }}</td>
                    <td class="py-2 px-2 text-end font-semibold">{{ number_format($line->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="mt-6">
        <h4 class="text-sm font-semibold text-slate-800 mb-2">{{ $lbl('VAT Summary') }}</h4>
        <table class="w-full text-sm border border-slate-300">
            <thead>
                <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                    <th class="py-2 px-2 border-e border-slate-300">{{ $lbl('Tax Code') }}</th>
                    <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Tax Rate') }}</th>
                    <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Taxable Amount') }}</th>
                    <th class="py-2 px-2 border-e border-slate-300 text-end">{{ $lbl('Tax Amount') }}</th>
                    <th class="py-2 px-2 text-end">{{ $lbl('Including Tax') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($vatGroups as $group)
                    <tr class="border-b border-slate-200">
                        <td class="py-2 px-2 border-e border-slate-100 text-center">{{ $group['code'] }}</td>
                        <td class="py-2 px-2 border-e border-slate-100 text-end">{{ $group['rate'] }}%</td>
                        <td class="py-2 px-2 border-e border-slate-100 text-end">{{ number_format($group['taxable'], 2) }}</td>
                        <td class="py-2 px-2 border-e border-slate-100 text-end">{{ number_format($group['tax'], 2) }}</td>
                        <td class="py-2 px-2 text-end">{{ number_format($group['taxable'] + $group['tax'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mt-6 flex justify-end">
        <table class="text-sm" style="min-width: 320px;">
            <tbody>
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Total Excluding VAT') }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['subtotal'] + $ldTotal, 2) }}</td></tr>
                @if ($ldTotal > 0)
                    <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Item discounts') }}</td><td class="py-1 text-end font-medium">-{{ $doc['currency'] ?? 'SAR' }} {{ number_format($ldTotal, 2) }}</td></tr>
                @endif
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Discount') }}{{ $discPct }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['discount_total'] ?? 0, 2) }}</td></tr>
                {{-- No "other charges" concept on an invoice in this app — always 0.00, matching the source document's own blank/zero row. --}}
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Other Charges') }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} 0.00</td></tr>
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Total Taxable Amount') }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['subtotal'] - ($doc['discount_total'] ?? 0), 2) }}</td></tr>
                <tr><td class="py-1 pe-6 text-slate-600">{{ $lbl('Total VAT') }}</td><td class="py-1 text-end font-medium">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['vat_total'], 2) }}</td></tr>
                <tr class="border-t-2 border-slate-800"><td class="py-1.5 pe-6 font-bold text-slate-900">{{ $lbl('Total Amount Including VAT') }}</td><td class="py-1.5 text-end font-bold text-slate-900">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['total'], 2) }}</td></tr>
                @foreach ($doc['extra_rows'] ?? [] as $row)
                    @php
                        $rowColor = match ($row['variant'] ?? null) {
                            'red' => 'font-semibold text-red-600',
                            'green' => 'font-semibold text-emerald-600',
                            default => ($row['emphasis'] ?? false) ? 'font-semibold text-brand-700' : 'text-slate-600',
                        };
                    @endphp
                    <tr><td class="py-1 pe-6 {{ $rowColor }}">{{ $row['label'] }}</td><td class="py-1 text-end {{ $rowColor }}">{{ $row['currency'] ?? ($doc['currency'] ?? 'SAR') }} {{ number_format($row['value'], 2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mt-4 text-sm text-slate-600">
        <span class="font-semibold text-slate-700">{{ $lbl('Amount in Words') }}:</span>
        {{ $languageMode === 'arabic_only' ? \App\Support\NumberToWords::arabicRiyals($doc['total']) : \App\Support\NumberToWords::sar($doc['total'], 'SAR') }}
    </div>

    @if (!empty($doc['notes']))
        <div class="mt-4 text-sm">
            <h4 class="font-semibold text-slate-800">{{ $lbl('Notes') }}</h4>
            @include('documents.print.notes-list', ['text' => $doc['notes'], 'accent' => $accent])
        </div>
    @endif

    @if ($company->stamp_path)
        <div class="mt-8 flex justify-center">
            <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ __('Company stamp') }}" class="h-32 w-32 object-contain">
        </div>
    @endif

    @include('documents.print.signature')

    <div class="mt-6 text-center text-xs text-slate-400">
        {{ $company->name }} @if ($company->name_ar) — {{ $company->name_ar }} @endif &nbsp;·&nbsp; {{ __('Page 1 of 1') }} &nbsp;·&nbsp; {{ $doc['number'] }}
    </div>

@elseif ($layout === 'distribution_classic')
    {{-- "Distribution Classic": modeled 1:1 on a real wholesale/trading
         company's tax invoice a user shared — a dense, every-field-on-
         the-page layout typical of Gulf distribution/trading ERPs:
         plain two-column company header (English left, Arabic right, no
         boxed title bar), a tan "Tax Invoice" title box with the invoice
         number beside it, a dashed-border info grid (Hijri + Gregorian
         date + time, customer code/name/C.R./VAT, phone/address, payment
         terms/supply date/ref.), an RTL-first items table (column order
         follows $tableDirection, matching the source document), a
         three-column totals grid ending in a bilingual amount-in-words
         bar, a single IBAN strip, and a Received-By / QR / Issued-By
         signature row. Fields this app has no real concept of (shipping
         cost, other expenses, a separate reference number) render as
         "—"/0.00 placeholders rather than invented data — same
         convention "Retail Classic" already set for its own "Other
         Charges" row. --}}
    @php
        $dcHijri = \App\Support\HijriDate::format($doc['date']);
        $dcTime = \App\Support\PlatformFormat::time($doc['issue_time'] ?? $doc['date']);
        $dcParty = $doc['party'];
        $dcTotalQty = $doc['lines']->sum(fn ($l) => (float) $l->quantity);
        $dcPaid = collect($doc['extra_rows'] ?? [])->first(fn ($r) => ($r['label'] ?? '') === __('Paid'))['value'] ?? 0;
        $dcBalance = collect($doc['extra_rows'] ?? [])->first(fn ($r) => in_array($r['label'] ?? '', [__('Balance due'), __('Overpaid')]))['value'] ?? max($doc['total'] - $dcPaid, 0);
        $dcRates = $doc['lines']->pluck('vat_rate')->unique();
        $dcVatLabel = $dcRates->count() === 1 ? $lbl('Total VAT').' '.rtrim(rtrim(number_format($dcRates->first(), 2), '0'), '.').'%' : $lbl('Total VAT');
        $dcBank = $doc['bank_account'] ?? null;
    @endphp

    <div class="flex items-start justify-between gap-6 text-sm">
        @if ($showEn)
            <div class="leading-relaxed text-slate-900">
                <h1 class="text-base font-bold">{{ $company->name }}</h1>
                @if ($company->address)<p>{{ $company->address }}</p>@endif
                @if ($company->cr_number)<p>C - R - {{ $company->cr_number }}</p>@endif
                @if ($company->vat_number)<p>Vat No. : {{ $company->vat_number }}</p>@endif
            </div>
        @endif
        @if ($showAr)
            <div class="leading-relaxed text-slate-900 text-end" dir="rtl">
                <h1 class="text-base font-bold">{{ $company->name_ar ?: $company->name }}</h1>
                @if ($company->address)<p>{{ $company->address }}</p>@endif
                @if ($company->cr_number)<p>{{ $company->cr_number }} - س.ت</p>@endif
                @if ($company->vat_number)<p>: الرقم الضريبي {{ $company->vat_number }}</p>@endif
            </div>
        @endif
    </div>

    <div class="mt-4 flex items-center justify-between gap-4">
        <div class="rounded border border-amber-300 bg-amber-50 px-10 py-2 text-center">
            @if ($showAr)<div class="font-bold text-slate-900" dir="rtl">{{ $doc['type_label_ar'] ?? 'فاتورة ضريبية' }}</div>@endif
            @if ($showEn)<div class="font-semibold text-slate-700">{{ $doc['type_label'] }}</div>@endif
        </div>
        <div class="text-sm font-semibold text-slate-900">{{ $lbl('Invoice No') }} : {{ $doc['number'] }}</div>
    </div>

    @php
        $dcRow = function (array $cells) {
            return $cells;
        };
        $dcInfoRows = array_values(array_filter([
            $dcRow([
                ['en' => 'Hijri date', 'ar' => 'التاريخ الهجري', 'value' => $dcHijri ?: '—'],
                ['en' => 'Time', 'ar' => 'الوقت', 'value' => $dcTime],
                ['en' => 'Gregorian Date', 'ar' => 'التاريخ الميلادي', 'value' => \App\Support\PlatformFormat::date($doc['date'])],
            ]),
            $dcRow([
                ['en' => 'Customer No', 'ar' => 'رقم العميل', 'value' => $dcParty->client_code ?? ($dcParty->supplier_code ?? '—')],
                ['en' => 'Customer Name', 'ar' => 'أسم العميل', 'value' => $bilingualName($dcParty->name, $dcParty->name_ar ?? null), 'wide' => true],
            ]),
            $dcRow([
                ['en' => 'Customer C.R.', 'ar' => 'السجل التجاري للعميل', 'value' => $dcParty->cr_number ?? '—'],
                ['en' => 'Customer VAT No', 'ar' => 'الرقم الضريبي للعميل', 'value' => $dcParty->vat_number ?? '—'],
            ]),
            $dcRow([
                ['en' => 'Tele No.', 'ar' => 'رقم الهاتف', 'value' => $dcParty->phone ?? $dcParty->mobile ?? '—'],
                ['en' => 'Address', 'ar' => 'العنوان', 'value' => method_exists($dcParty, 'fullAddress') ? ($dcParty->fullAddress() ?: '—') : '—', 'wide' => true],
            ]),
            $dcRow([
                ['en' => 'Terms of Payment', 'ar' => 'طريقة الدفع', 'value' => ($doc['payment_method'] ?? null) ?: $primary('Credit', 'آجل')],
                ['en' => 'Supply Date', 'ar' => 'تاريخ التوريد', 'value' => \App\Support\PlatformFormat::date($doc['date'])],
                ['en' => 'Ref. No.', 'ar' => 'رقم المرجع', 'value' => ! empty($doc['customer_po']) ? $doc['customer_po'] : '—'],
            ]),
        ]));
    @endphp
    <div class="mt-4 border border-dashed border-slate-400 text-xs">
        @foreach ($dcInfoRows as $i => $row)
            <div class="flex {{ $i > 0 ? 'border-t border-dashed border-slate-300' : '' }}">
                @foreach ($row as $cell)
                    <div class="flex-1 px-2 py-1.5 flex items-center justify-between gap-2 {{ !$loop->last ? 'border-e border-dashed border-slate-300' : '' }}">
                        @if ($showEn)<span class="text-slate-500">{{ $cell['en'] }} :</span>@endif
                        <span class="font-semibold text-slate-900 text-end">{{ $cell['value'] }}</span>
                        @if ($showAr)<span class="text-slate-500" dir="rtl">: {{ $cell['ar'] }}</span>@endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>

    <table class="w-full text-xs mt-4 border border-slate-400">
        <thead>
            <tr class="bg-slate-100 text-slate-700">
                <th class="border border-slate-300 px-1.5 py-1.5">{{ $lbl('Sr.') }}</th>
                <th class="border border-slate-300 px-1.5 py-1.5">{{ $lbl('Item Code') }}</th>
                <th class="border border-slate-300 px-1.5 py-1.5 text-start">{{ $lbl('Description') }}</th>
                <th class="border border-slate-300 px-1.5 py-1.5">{{ $lbl('Qty') }}</th>
                @if ($showUnitLabels)<th class="border border-slate-300 px-1.5 py-1.5">{{ $lbl('Unit') }}</th>@endif
                <th class="border border-slate-300 px-1.5 py-1.5 text-end">{{ $lbl('Price') }}</th>
                <th class="border border-slate-300 px-1.5 py-1.5 text-end">{{ $lbl('Total') }}</th>
                @if ($showVatColumn)
                    <th class="border border-slate-300 px-1.5 py-1.5 text-end">{{ $lbl('VAT %') }}</th>
                    <th class="border border-slate-300 px-1.5 py-1.5 text-end">{{ $lbl('VAT Value') }}</th>
                @endif
                <th class="border border-slate-300 px-1.5 py-1.5 text-end">{{ $lbl('Total With VAT') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc['lines'] as $index => $line)
                <tr>
                    <td class="border border-slate-300 px-1.5 py-1.5 text-center">{{ $index + 1 }}</td>
                    <td class="border border-slate-300 px-1.5 py-1.5 text-center">{{ $line->item?->sku ?: '—' }}</td>
                    <td class="border border-slate-300 px-1.5 py-1.5">
                        {{ $primary($line->description, $line->name_ar) }}
                        @if ($showItemDescription && $secondary($line->name_ar))<span class="block text-slate-500" dir="rtl">{{ $line->name_ar }}</span>@endif
                    </td>
                    <td class="border border-slate-300 px-1.5 py-1.5 text-center">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }}</td>
                    @if ($showUnitLabels)<td class="border border-slate-300 px-1.5 py-1.5 text-center">{{ ($line->unit?->symbol ?: $line->unit?->nameFor(app()->getLocale())) ?? $line->item?->unit ?? '—' }}</td>@endif
                    <td class="border border-slate-300 px-1.5 py-1.5 text-end">@include('documents.print.partials.line-price', ['line' => $line])</td>
                    <td class="border border-slate-300 px-1.5 py-1.5 text-end">{{ number_format($line->quantity * $line->unit_price, 2) }}</td>
                    @if ($showVatColumn)
                        <td class="border border-slate-300 px-1.5 py-1.5 text-end">{{ rtrim(rtrim(number_format($line->vat_rate, 2), '0'), '.') }}</td>
                        <td class="border border-slate-300 px-1.5 py-1.5 text-end">{{ number_format($line->vat_amount, 2) }}</td>
                    @endif
                    <td class="border border-slate-300 px-1.5 py-1.5 text-end font-semibold">{{ number_format($line->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="mt-4 grid grid-cols-3 gap-2 text-xs">
        <table class="border border-slate-300 w-full"><tbody>
            <tr class="border-b border-slate-200"><td class="px-2 py-1.5 font-semibold text-slate-900">{{ number_format($doc['subtotal'] + $ldTotal, 2) }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Amount') }}</td></tr>
            @if ($ldTotal > 0)
                <tr class="border-b border-slate-200"><td class="px-2 py-1.5 font-semibold text-slate-900">-{{ number_format($ldTotal, 2) }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Item discounts') }}</td></tr>
            @endif
            <tr class="border-b border-slate-200"><td class="px-2 py-1.5 font-semibold text-slate-900">{{ number_format($doc['discount_total'] ?? 0, 2) }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Discount') }}{{ $discPct }}</td></tr>
            <tr><td class="px-2 py-1.5 font-semibold text-slate-900">{{ number_format($doc['subtotal'] - ($doc['discount_total'] ?? 0), 2) }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Amount After Discount') }}</td></tr>
        </tbody></table>
        <table class="border border-slate-300 w-full"><tbody>
            <tr class="border-b border-slate-200"><td class="px-2 py-1.5 font-semibold text-slate-900">{{ rtrim(rtrim(number_format($dcTotalQty, 2), '0'), '.') }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Total Qty') }}</td></tr>
            <tr class="border-b border-slate-200"><td class="px-2 py-1.5 font-semibold text-slate-900">{{ number_format($dcPaid, 2) }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Payment') }}</td></tr>
            <tr><td class="px-2 py-1.5 font-semibold text-slate-900">{{ number_format($dcBalance, 2) }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Cust Balance') }}</td></tr>
        </tbody></table>
        <table class="border border-slate-300 w-full"><tbody>
            <tr class="border-b border-slate-200"><td class="px-2 py-1.5 font-semibold text-slate-900">0.00</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Shipping Cost') }}</td></tr>
            <tr class="border-b border-slate-200"><td class="px-2 py-1.5 font-semibold text-slate-900">0.00</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $lbl('Other expenses') }}</td></tr>
            <tr><td class="px-2 py-1.5 font-semibold text-slate-900">{{ number_format($doc['vat_total'], 2) }}</td><td class="px-2 py-1.5 text-end text-slate-500">{{ $dcVatLabel }}</td></tr>
        </tbody></table>
    </div>

    <div class="mt-2 flex border border-slate-300 text-xs">
        <div class="flex-1 px-3 py-2 border-e border-slate-300">
            @if ($showAr)<p dir="rtl">{{ \App\Support\NumberToWords::arabicRiyals($doc['total']) }}</p>@endif
            @if ($showEn)<p>{{ \App\Support\NumberToWords::sar($doc['total'], $doc['currency'] ?? 'SAR') }}</p>@endif
        </div>
        <div class="w-40 px-3 py-2 flex items-center justify-center text-center font-semibold text-slate-600">{{ $lbl('Writing Amount') }} :</div>
    </div>

    @if ($dcBank)
        <div class="mt-2 border border-slate-300 py-2 text-center text-xs font-semibold text-slate-800">
            {{ $lbl('IBAN') }} - {{ $dcBank->iban }} @if ($dcBank->bank_name) {{ $dcBank->bank_name }} @endif
        </div>
    @endif

    <div class="mt-6 grid grid-cols-3 items-start text-xs">
        <div>
            <p class="font-semibold text-slate-700">{{ $lbl('Received By') }} :</p>
            <p class="mt-3 text-slate-500">{{ $lbl('Name') }} : ______________________</p>
            <p class="mt-3 text-slate-500">{{ $lbl('Signature') }} : ______________________</p>
        </div>
        <div class="flex justify-center">
            @if (!empty($doc['qr_code']))
                <img src="data:image/png;base64,{{ $doc['qr_code'] }}" alt="{{ __('ZATCA QR code') }}" class="h-28 w-28">
            @endif
        </div>
        <div class="text-end">
            <p class="font-semibold text-slate-700">{{ $lbl('Issued By') }} :</p>
            <p class="mt-3 text-slate-500">{{ $lbl('Name') }} : {{ $doc['salesperson']->name ?? '______________________' }}</p>
            <p class="mt-3 text-slate-500">{{ $lbl('Signature') }} : ______________________</p>
        </div>
    </div>

    <div class="mt-6 text-center text-[10px] text-slate-400">{{ __('Page 1 of 1') }}</div>

@else
    {{-- minimal / bordered / boxed — a single professional foundation
         shared by all three, differentiated only by the left accent
         stripe (bordered) and the fully accent-filled totals card
         (boxed). This is what every zero-config company sees, including
         every real ZATCA tax invoice PlatformInvoiceService generates
         for a subscription payment — so it needed to look like a real
         business's invoice, not a bare table. --}}
    <div class="h-1.5 rounded-full mb-6" style="background-color: {{ $accent }}"></div>

    <div class="flex justify-between items-start {{ $layout === 'bordered' ? 'border-s-4 ps-4' : '' }}" @if ($layout === 'bordered') style="border-color: {{ $accent }}" @endif>
        <div class="flex items-center gap-4">
            @if ($showLogo && $company->logo_path)
                <img src="{{ Storage::url($company->logo_path) }}" alt="{{ $company->name }}" class="h-16 w-16 rounded-xl object-cover ring-1 ring-slate-100 shadow-sm">
            @endif
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-slate-900">{{ $primary($company->name, $company->name_ar) }}</h1>
                @if ($secondary($company->name_ar))<p class="text-sm font-medium text-slate-600" dir="rtl">{{ $company->name_ar }}</p>@endif
                @if ($company->vat_number)
                    <span class="mt-1.5 inline-flex items-center rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600">{{ $lbl('VAT') }} {{ $company->vat_number }}</span>
                @endif
                @if ($company->address)<p class="mt-1 text-sm text-slate-500">{{ $company->address }}</p>@endif
            </div>
        </div>
        <div class="text-end">
            <span class="inline-block rounded-full px-4 py-1.5 text-sm font-bold text-white" style="background-color: {{ $accent }}">
                {{ $primary($doc['type_label'], $doc['type_label_ar'] ?? null) }}
            </span>
            @if ($secondary($doc['type_label_ar'] ?? null))<p class="mt-1 text-xs text-slate-400" dir="rtl">{{ $doc['type_label_ar'] }}</p>@endif
            <p class="mt-2 text-sm font-semibold text-slate-700">{{ $doc['number'] }}</p>
            <p class="text-sm text-slate-500">{{ $doc['date_label'] }}: {{ $issuedDisplay }}</p>
            @if (!empty($doc['date2']))<p class="text-sm text-slate-500">{{ $doc['date2_label'] }}: {{ \App\Support\PlatformFormat::date($doc['date2']) }}</p>@endif
            @if (!empty($doc['customer_po']))<p class="text-sm text-slate-500">{{ $lbl('Customer PO') }}: {{ $doc['customer_po'] }}</p>@endif
            @if (!empty($doc['payment_method']))<p class="text-sm text-slate-500">{{ $lbl('Payment method') }}: {{ $doc['payment_method'] }}</p>@endif
        </div>
    </div>
    @include('documents.print.payment-status-badge', ['doc' => $doc, 'primary' => $primary, 'secondary' => $secondary])

    <div class="mt-8 grid grid-cols-2 gap-4">
        <div class="rounded-2xl border border-slate-100 bg-slate-50 p-4 shadow-card">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ $primary($doc['party_label'], $doc['party_label_ar'] ?? null) }}</h3>
            <p class="mt-1.5 font-semibold text-slate-800">{{ $primary($doc['party']->name, $doc['party']->name_ar ?? null) }}</p>
            @if ($secondary($doc['party']->name_ar ?? null))<p class="text-sm text-slate-500" dir="rtl">{{ $doc['party']->name_ar }}</p>@endif
            @if ($showPartyVatNumber && $doc['party']->vat_number)<p class="mt-1 text-sm text-slate-500">{{ $lbl('VAT') }}: {{ $doc['party']->vat_number }}</p>@endif
            @if (method_exists($doc['party'], 'fullAddress') && $doc['party']->fullAddress())<p class="text-sm text-slate-500">{{ $doc['party']->fullAddress() }}</p>@endif
            @if (!empty($doc['party']->email))<p class="text-sm text-slate-500">{{ $doc['party']->email }}</p>@endif
        </div>
        <div class="rounded-2xl border border-slate-100 bg-slate-50 p-4 shadow-card text-end">
            @if (!empty($doc['qr_code']))
                <img src="data:image/png;base64,{{ $doc['qr_code'] }}" alt="{{ $lbl('ZATCA QR code') }}" class="ms-auto h-32 w-32" onerror="this.style.display='none'">
            @endif
        </div>
    </div>

    <div class="mt-8 overflow-hidden rounded-2xl border border-slate-100 shadow-card">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start text-white" style="background-color: {{ $tableHeaderColor ?: $accent }}">
                    <th class="py-3 px-4 text-xs font-semibold uppercase tracking-wide border-e border-white/30">{{ $lbl('Description') }}</th>
                    <th class="py-3 px-4 w-[10%] text-end text-xs font-semibold uppercase tracking-wide border-e border-white/30">{{ $lbl('Qty') }}</th>
                    <th class="py-3 px-4 w-[18%] text-end text-xs font-semibold uppercase tracking-wide @if ($showVatColumn) border-e border-white/30 @endif">{{ $lbl('Unit price') }}</th>
                    @if ($showVatColumn)
                        <th class="py-3 px-4 w-[17%] text-end text-xs font-semibold uppercase tracking-wide border-e border-white/30">{{ $lbl('VAT') }}</th>
                    @endif
                    <th class="py-3 px-4 w-[16%] text-end text-xs font-semibold uppercase tracking-wide">{{ $lbl('Total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($doc['lines'] as $i => $line)
                    <tr class="{{ $i % 2 === 1 ? 'bg-slate-50/70' : '' }} border-b border-slate-100 last:border-0">
                        <td class="py-3 px-4 border-e border-slate-100">
                            {{ $primary($line->description, $line->name_ar) }}
                            @if ($secondary($line->name_ar))<span class="block text-xs text-slate-500" dir="rtl">{{ $line->name_ar }}</span>@endif
                            @if ($showItemDescription && !empty($line->item_description))<span class="block mt-1 text-xs text-slate-500">{{ $line->item_description }}</span>@endif
                        </td>
                        <td class="py-3 px-4 text-end border-e border-slate-100">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }} @if ($showUnitLabels)<span class="text-xs text-slate-400">{{ ($line->unit?->symbol ?: $line->unit?->nameFor(app()->getLocale())) ?? $line->item?->unit }}</span>@endif</td>
                        <td class="py-3 px-4 text-end @if ($showVatColumn) border-e border-slate-100 @endif">@include('documents.print.partials.line-price', ['line' => $line, 'prefix' => $doc['currency'] ?? 'SAR'])</td>
                        @if ($showVatColumn)
                            <td class="py-3 px-4 text-end border-e border-slate-100">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($line->vat_amount, 2) }}</td>
                        @endif
                        <td class="py-3 px-4 text-end font-medium text-slate-900">{{ $doc['currency'] ?? 'SAR' }} {{ number_format($line->line_total, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @php $boxed = $layout === 'boxed'; @endphp
    <div class="mt-6 flex justify-end">
        <div class="w-full max-w-xs space-y-2 rounded-2xl border p-4 text-sm shadow-card {{ $boxed ? 'text-white border-transparent' : 'border-slate-100' }}" @if ($boxed) style="background-color: {{ $totalsColor }}" @endif>
            <div class="flex justify-between {{ $boxed ? 'text-white/80' : 'text-slate-500' }}"><span>{{ $lbl('Subtotal') }}</span><span>{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['subtotal'] + $ldTotal, 2) }}</span></div>
            @if ($ldTotal > 0)
                <div class="flex justify-between {{ $boxed ? 'text-white/80' : 'text-slate-500' }}"><span>{{ $lbl('Item discounts') }}</span><span>-{{ $doc['currency'] ?? 'SAR' }} {{ number_format($ldTotal, 2) }}</span></div>
            @endif
            @if (($doc['discount_total'] ?? 0) > 0)
                <div class="flex justify-between {{ $boxed ? 'text-white/80' : 'text-slate-500' }}"><span>{{ $lbl('Discount') }}@if (! empty($doc['discount_percent'])) ({{ rtrim(rtrim(number_format($doc['discount_percent'], 2), '0'), '.') }}%)@endif</span><span>-{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['discount_total'], 2) }}</span></div>
            @endif
            <div class="flex justify-between {{ $boxed ? 'text-white/80' : 'text-slate-500' }}"><span>{{ $lbl('VAT') }}</span><span>{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['vat_total'], 2) }}</span></div>
            @if ($boxed)
                <div class="flex justify-between border-t border-white/30 pt-2 text-base font-bold text-white"><span>{{ $lbl('Total') }}</span><span>{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['total'], 2) }}</span></div>
            @else
                <div class="flex justify-between rounded-xl px-3 py-2 text-base font-bold text-white" style="background-color: {{ $totalsColor }}"><span>{{ $lbl('Total') }}</span><span>{{ $doc['currency'] ?? 'SAR' }} {{ number_format($doc['total'], 2) }}</span></div>
            @endif
            @foreach ($doc['extra_rows'] ?? [] as $row)
                @php
                    $rowColor = 'text-slate-500';
                    if ($boxed) {
                        $rowColor = 'text-white/80';
                    } elseif (($row['variant'] ?? null) === 'red') {
                        $rowColor = 'font-semibold text-red-600';
                    } elseif (($row['variant'] ?? null) === 'green') {
                        $rowColor = 'font-semibold text-emerald-600';
                    } elseif ($row['emphasis'] ?? false) {
                        $rowColor = 'font-semibold text-brand-700';
                    }
                @endphp
                <div class="flex justify-between {{ $rowColor }}"><span>{{ $row['label'] }}</span><span>{{ $row['currency'] ?? ($doc['currency'] ?? 'SAR') }} {{ number_format($row['value'], 2) }}</span></div>
            @endforeach
        </div>
    </div>

    @if ($bankAccounts->isNotEmpty())
        @php $ba = $bankAccounts->first(); @endphp
        <div class="mt-8 rounded-2xl border border-slate-100 bg-slate-50 p-4 shadow-card text-sm">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-400 mb-1.5">{{ $lbl('Payment details') }}</h4>
            <p class="text-slate-600">
                {{ $ba->name }}
                @if ($ba->bank_name) — {{ $ba->bank_name }} @endif
                @if ($ba->iban) — {{ $lbl('IBAN') }}: {{ $ba->iban }} @endif
            </p>
        </div>
    @endif

    @if (!empty($doc['notes']))
        <div class="mt-6 pt-4 border-t border-slate-100 text-sm">
            @include('documents.print.notes-list', ['text' => $doc['notes'], 'accent' => $accent, 'class' => 'text-slate-500'])
        </div>
    @endif

    @if ($template && ($template->notes_en || $template->notes_ar))
        <div class="mt-2 text-sm">
            @include('documents.print.template-notes', ['en' => $template->notes_en, 'ar' => $template->notes_ar, 'primary' => $primary, 'secondary' => $secondary, 'accent' => $accent, 'class' => 'text-slate-400'])
        </div>
    @endif

    @if ($template && ($template->terms_en || $template->terms_ar))
        <div class="mt-4 pt-2 text-sm">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ $lbl('Terms & Conditions') }}</h4>
            @include('documents.print.template-notes', ['en' => $template->terms_en, 'ar' => $template->terms_ar, 'primary' => $primary, 'secondary' => $secondary, 'accent' => $accent, 'class' => 'text-slate-500'])
        </div>
    @endif

    @if ($company->stamp_path)
        <div class="mt-8 flex justify-end">
            <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ __('Company stamp') }}" class="h-28 w-28 object-contain">
        </div>
    @endif

    @include('documents.print.signature')

    <div class="mt-10 border-t border-slate-100 pt-4 text-center text-xs text-slate-400">
        {{ $company->name }} @if ($company->name_ar) — {{ $company->name_ar }} @endif &nbsp;·&nbsp; {{ $doc['number'] }}
    </div>
@endif

@if ($template && $template->footer_path)
    <img src="{{ Storage::url($template->footer_path) }}" alt="" class="w-full object-contain mt-8">
@endif

@include('documents.print.terms-and-conditions', ['doc' => $doc])

</div>

</div>
