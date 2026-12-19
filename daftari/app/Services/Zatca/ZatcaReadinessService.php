<?php

namespace App\Services\Zatca;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\ZatcaInvoiceLog;
use App\Support\Zatca\UnitCode;
use Throwable;

/**
 * A pre-go-live check of everything about a company's master data and
 * settings that makes ZATCA reject a document, found before the first real
 * invoice instead of after. Read-only: it never calls ZATCA and never
 * changes data. Each check is ok / warn / fail with a plain-language
 * detail the user can act on.
 */
class ZatcaReadinessService
{
    public function __construct(private ZatcaCertificateService $certificates)
    {
    }

    /** @return list<array{key: string, status: 'ok'|'warn'|'fail', title: string, detail: string}> */
    public function check(Company $company): array
    {
        $checks = [];
        $add = function (string $key, string $status, string $title, string $detail) use (&$checks) {
            $checks[] = ['key' => $key, 'status' => $status, 'title' => $title, 'detail' => $detail];
        };

        // Mode and environment.
        if ($company->zatcaIntegrationMode() !== Company::ZATCA_MODE_PHASE2) {
            $add('mode', 'fail', __('ZATCA mode'), __('Phase 2 is not the selected mode.'));
        } else {
            $add('mode', 'ok', __('ZATCA mode'), __('Phase 2 is selected.'));
        }

        $add('onboarded', $company->isZatcaOnboarded() ? 'ok' : 'fail', __('Onboarding'), $company->isZatcaOnboarded()
            ? __('Onboarded with a production certificate.')
            : __('Not onboarded yet — complete the compliance check and obtain the production certificate.'));

        $add('environment', $company->zatca_environment === 'production' ? 'ok' : 'warn', __('Environment'), $company->zatca_environment === 'production'
            ? __('Production.')
            : __('Currently ":env". Invoices sent there are not real tax invoices until you switch to production.', ['env' => $company->zatca_environment]));

        // Certificate validity.
        $certificate = $company->zatca_production_csid ?: $company->zatca_compliance_csid;
        if ($certificate) {
            try {
                $days = (int) now()->diffInDays($this->certificates->validTo($certificate), false);
                $status = $days < 0 ? 'fail' : ($days <= 30 ? 'warn' : 'ok');
                $add('certificate', $status, __('Certificate validity'), $days < 0
                    ? __('The certificate has expired.')
                    : __('Valid for another :days days.', ['days' => $days]));
            } catch (Throwable) {
                $add('certificate', 'warn', __('Certificate validity'), __('The stored certificate could not be read.'));
            }
        }

        // Seller identity and address.
        $vat = (string) $company->vat_number;
        $vatOk = (bool) preg_match('/^3\d{13}3$/', $vat);
        $add('vat_number', $vatOk ? 'ok' : 'fail', __('VAT registration number'), $vatOk
            ? __('15 digits, starting and ending with 3.')
            : __('Must be 15 digits, starting and ending with 3.'));

        $add('cr_number', filled($company->cr_number) ? 'ok' : 'fail', __('Commercial registration number'), filled($company->cr_number)
            ? __('On file.')
            : __('Missing — it is sent as the seller identification.'));

        $missingAddress = collect([
            __('street') => $company->street_name ?: $company->address,
            __('building number') => $company->building_number,
            __('district') => $company->district,
            __('city') => $company->city,
            __('postal code') => $company->postal_code,
        ])->filter(fn ($v) => blank($v))->keys();
        $add('address', $missingAddress->isEmpty() ? 'ok' : 'fail', __('Seller address'), $missingAddress->isEmpty()
            ? __('Complete.')
            : __('Missing: :fields. ZATCA requires them on every invoice.', ['fields' => $missingAddress->implode(', ')]));

        $add('currency', $company->currency === 'SAR' ? 'ok' : 'fail', __('Base currency'), $company->currency === 'SAR'
            ? __('SAR.')
            : __('ZATCA submission only supports invoices in SAR.'));

        $tz = $company->timezone ?: config('app.timezone');
        $add('timezone', $tz === 'Asia/Riyadh' ? 'ok' : 'warn', __('Company timezone'), $tz === 'Asia/Riyadh'
            ? __('Asia/Riyadh.')
            : __('Set to ":tz". Invoice dates and times are stamped in that timezone; use Asia/Riyadh so late-night invoices carry the correct Saudi date.', ['tz' => $tz]));

        // Units.
        $badUnits = Unit::where('company_id', $company->id)->whereNotNull('code')->where('code', '!=', '')->get()
            ->filter(fn (Unit $u) => ! in_array(strtoupper($u->code), UnitCode::allowed(), true));
        $badItemCodes = Item::where('company_id', $company->id)->whereNotNull('unit_code')->where('unit_code', '!=', '')->distinct()->pluck('unit_code')
            ->filter(fn ($c) => ! in_array(strtoupper($c), UnitCode::allowed(), true));
        $unitProblems = $badUnits->pluck('code')->merge($badItemCodes)->unique();
        $add('units', $unitProblems->isEmpty() ? 'ok' : 'warn', __('Unit codes'), $unitProblems->isEmpty()
            ? __('Every unit uses a valid UN/ECE code.')
            : __('These codes are not valid UN/ECE codes and are sent as PCE instead: :codes. Fix them in Settings → Units.', ['codes' => $unitProblems->take(8)->implode(', ')]));

        // Tax rates that need an exemption reason.
        $taxProblems = TaxRate::where('company_id', $company->id)->where('is_active', true)->get()
            ->filter(fn (TaxRate $t) => $t->needsExemptionReason()
                && ($t->type === TaxRate::TYPE_NOT_SUBJECT ? blank($t->exemption_reason_text) : blank($t->exemption_reason_code)));
        $add('tax_rates', $taxProblems->isEmpty() ? 'ok' : 'fail', __('Tax rates'), $taxProblems->isEmpty()
            ? __('Every zero-rated, exempt or out-of-scope rate carries its ZATCA reason.')
            : __('Missing the required exemption reason: :names.', ['names' => $taxProblems->pluck('name')->implode(', ')]));

        // Buyers with partial identification used on standard invoices.
        $badClients = Client::where('company_id', $company->id)->whereNotNull('vat_number')->where('vat_number', '!=', '')->get()
            ->filter(fn (Client $c) => ! preg_match('/^3\d{13}3$/', (string) $c->vat_number));
        $add('client_vat', $badClients->isEmpty() ? 'ok' : 'warn', __('Customer VAT numbers'), $badClients->isEmpty()
            ? __('Every customer VAT number has a valid format.')
            : __(':n customer(s) have a VAT number that is not 15 digits starting and ending with 3 — e.g. :names.', ['n' => $badClients->count(), 'names' => $badClients->take(3)->pluck('name')->implode(', ')]));

        // Sync behaviour and backlog.
        $freq = $company->zatca_sync_frequency;
        $freqOk = $freq === 'instant' || $freq === 'hourly' || ($freq === 'daily');
        $add('sync', $freqOk ? 'ok' : 'warn', __('Sync frequency'), $freqOk
            ? __('Documents are submitted automatically (:freq).', ['freq' => $freq])
            : __('Set to ":freq". Simplified invoices must be reported within 24 hours and standard invoices cleared before delivery — use "instant" for both.', ['freq' => $freq ?: 'manual']));

        $failed = ZatcaInvoiceLog::where('company_id', $company->id)->where('status', 'failed')->where('created_at', '>=', now()->subDays(30))->count();
        $add('failed', $failed === 0 ? 'ok' : 'warn', __('Failed submissions'), $failed === 0
            ? __('None in the last 30 days.')
            : __(':n submission(s) failed in the last 30 days — review them on the ZATCA dashboard.', ['n' => $failed]));

        $stale = Invoice::where('company_id', $company->id)->where('currency', $company->currency)->whereNotIn('status', ['draft', 'cancelled'])
            ->where('is_imported', false)
            ->whereDoesntHave('zatcaInvoiceLogs', fn ($q) => $q->whereIn('status', ['cleared', 'reported']))
            ->where('created_at', '<=', now()->subHours(20))->where('created_at', '>=', now()->subDays(30))->count();
        $add('pending', $stale === 0 ? 'ok' : 'warn', __('Unsubmitted invoices'), $stale === 0
            ? __('Nothing is waiting beyond 20 hours.')
            : __(':n issued invoice(s) older than 20 hours have not been cleared or reported — the 24-hour reporting limit is close or passed.', ['n' => $stale]));

        return $checks;
    }
}
