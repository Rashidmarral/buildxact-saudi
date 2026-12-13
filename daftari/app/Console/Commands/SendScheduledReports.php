<?php

namespace App\Console\Commands;

use App\Mail\ScheduledReportMail;
use App\Models\Company;
use App\Models\ScheduledReport;
use App\Services\CompanyMailService;
use App\Services\Reports\ScheduledReportBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class SendScheduledReports extends Command
{
    protected $signature = 'reports:send-scheduled';

    protected $description = 'Email the reports that are scheduled for today';

    public function handle(ScheduledReportBuilder $builder, CompanyMailService $mailService): int
    {
        $today = now()->startOfDay();
        $sent = 0;

        ScheduledReport::withoutGlobalScopes()->where('is_active', true)->get()
            ->filter(fn (ScheduledReport $s) => $s->isDueOn($today))
            ->each(function (ScheduledReport $schedule) use ($builder, $mailService, $today, &$sent) {
                $company = Company::find($schedule->company_id);
                if (! $company || ! $company->isOperational()) {
                    return;
                }

                $this->deliver($schedule, $company, $builder, $mailService, $today);
                $sent++;
            });

        $this->info("Sent {$sent} scheduled report(s).");

        return self::SUCCESS;
    }

    /** Also used by the "Send now" button. */
    public function deliver(ScheduledReport $schedule, Company $company, ScheduledReportBuilder $builder, CompanyMailService $mailService, Carbon $today): void
    {
        $report = $builder->build($schedule, $company, $today);
        $mailService->applyFor($company);

        foreach ($schedule->recipientList() as $email) {
            Mail::to($email)->send(new ScheduledReportMail($company, $report));
        }

        $schedule->forceFill(['last_sent_at' => now()])->save();
    }
}
