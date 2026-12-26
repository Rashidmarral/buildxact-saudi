<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Zatca\ZatcaCertificateService;
use Illuminate\Console\Command;
use Throwable;

/**
 * The ZATCA production certificate (CSID) has a fixed validity window. The
 * day it lapses every clearance and report is rejected, and until now the
 * only warning was a banner on the ZATCA dashboard that nobody sees until
 * invoices start failing. This notifies the people with ZATCA access at 60,
 * 30, 14 and 7 days before expiry, and once it has expired.
 */
class SendZatcaCertificateExpiryReminders extends Command
{
    protected $signature = 'zatca:send-certificate-expiry-reminders';

    protected $description = 'Warn users with ZATCA access before the company ZATCA certificate expires';

    public function handle(ZatcaCertificateService $certificates): int
    {
        $sent = 0;

        Company::query()->where(function ($q) {
            $q->whereNotNull('zatca_production_csid')->orWhereNotNull('zatca_compliance_csid');
        })->get()->each(function (Company $company) use ($certificates, &$sent) {
            if ($company->isDemo() || ! $company->isZatcaOnboarded()) {
                return;
            }

            $certificate = $company->zatca_production_csid ?: $company->zatca_compliance_csid;

            try {
                $validTo = $certificates->validTo($certificate);
            } catch (Throwable) {
                return;
            }

            $days = (int) now()->diffInDays($validTo, false);
            $stage = match (true) {
                $days < 0 => 'expired',
                $days <= 7 => '7',
                $days <= 14 => '14',
                $days <= 30 => '30',
                $days <= 60 => '60',
                default => null,
            };
            if ($stage === null) {
                return;
            }

            $marker = $validTo->format('Y-m-d').':'.$stage;
            if ($company->zatca_expiry_reminded_for === $marker) {
                return;
            }

            $title = $stage === 'expired' ? __('ZATCA certificate has expired') : __('ZATCA certificate expires soon');
            $body = $stage === 'expired'
                ? __('Your ZATCA certificate expired on :date. Invoices can no longer be cleared or reported until you renew it.', ['date' => $validTo->format('Y-m-d')])
                : __('Your ZATCA certificate expires on :date (in :days days). Renew it in time so invoice submission does not stop.', ['date' => $validTo->format('Y-m-d'), 'days' => $days]);

            User::where('company_id', $company->id)->get()
                ->filter(fn (User $u) => $u->hasPermission('zatca'))
                ->each(fn (User $u) => $u->notify(new GenericNotification(
                    category: 'alerts', title: $title, body: $body,
                    url: route('app.zatca.dashboard', [], false), icon: 'zatca',
                )));

            $company->update(['zatca_expiry_reminded_for' => $marker]);
            $sent++;
        });

        $this->info("Sent ZATCA certificate expiry warnings for {$sent} compan".($sent === 1 ? 'y' : 'ies').'.');

        return self::SUCCESS;
    }
}
