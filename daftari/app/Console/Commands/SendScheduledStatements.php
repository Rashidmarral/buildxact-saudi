<?php

namespace App\Console\Commands;

use App\Http\Controllers\User\ClientStatementController;
use App\Mail\StatementMail;
use App\Models\Client;
use App\Models\Company;
use App\Services\CompanyMailService;
use App\Services\MpdfRenderer;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * Monthly statement of account to every client who owes money, for
 * companies that switched "Email statements automatically" on. Runs daily;
 * a company's statements go out on its chosen day of the month (1-28), and
 * each client is only ever sent one per calendar month, so re-running the
 * command (or a late scheduler) never double-sends.
 */
class SendScheduledStatements extends Command
{
    protected $signature = 'statements:send-scheduled';

    protected $description = 'Email monthly statements of account to clients with an outstanding balance';

    public function handle(CompanyMailService $mailService, MpdfRenderer $renderer, ClientStatementController $statements): int
    {
        $today = now();
        $sent = 0;

        $companies = Company::withoutGlobalScopes()
            ->where('auto_statements_enabled', true)
            ->where('auto_statements_day', min(28, $today->day))
            ->get();

        foreach ($companies as $company) {
            $clients = Client::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNotNull('email')->where('email', '!=', '')
                ->where(fn ($q) => $q->whereNull('last_auto_statement_at')->orWhere('last_auto_statement_at', '<', $today->copy()->startOfMonth()))
                ->get();

            foreach ($clients as $client) {
                try {
                    $payload = $statements->buildEmailPayload($client, $company, Request::create('/', 'GET', ['period' => 'this_year']), $renderer);

                    if ($payload['closingBalance'] <= 0.004) {
                        continue;
                    }

                    $mailService->applyFor($company);
                    Mail::to($client->email)->send(new StatementMail($client, $company, $payload['closingBalance'], $payload['pdf'], $payload['currency']));
                    $client->forceFill(['last_auto_statement_at' => now()])->save();
                    $sent++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        $this->info("Sent {$sent} statement(s).");

        return self::SUCCESS;
    }
}
