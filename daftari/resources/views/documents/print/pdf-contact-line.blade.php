{{-- A "call us" line at the foot of every document, from the company phone number set in
     Settings, so a customer holding the PDF can reach the company. Expects $company and the
     language flags ($showEn, $showAr, $languageMode) already in scope in pdf.blade.php. --}}
@if (! empty($company->phone))
    <table style="margin-top: 8px;">
        <tr><td style="text-align: center; font-size: 9pt; color: #475569; border-top: 0.5pt solid #e2e8f0; padding-top: 5px;">
            @if ($languageMode === 'arabic_only')
                <span class="ar">للتواصل والاستفسار: <span dir="ltr">{{ $company->phone }}</span></span>
            @elseif ($languageMode === 'english_only')
                For inquiries call: <span dir="ltr">{{ $company->phone }}</span>
            @else
                For inquiries call: <span dir="ltr">{{ $company->phone }}</span> &nbsp;·&nbsp; <span class="ar">للتواصل والاستفسار</span>
            @endif
        </td></tr>
    </table>
@endif
