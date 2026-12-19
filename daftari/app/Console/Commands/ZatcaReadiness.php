<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Zatca\ZatcaReadinessService;
use Illuminate\Console\Command;

class ZatcaReadiness extends Command
{
    protected $signature = 'zatca:readiness {company? : Company id (default: every company in Phase 2)}';

    protected $description = 'Check a company\'s settings and master data for anything ZATCA would reject, before going live';

    public function handle(ZatcaReadinessService $readiness): int
    {
        $companies = $this->argument('company')
            ? Company::whereKey($this->argument('company'))->get()
            : Company::where('zatca_integration_mode', Company::ZATCA_MODE_PHASE2)->get();

        if ($companies->isEmpty()) {
            $this->warn('No company to check.');

            return self::SUCCESS;
        }

        $failures = 0;
        foreach ($companies as $company) {
            $this->line('');
            $this->info("{$company->name} (#{$company->id})");
            foreach ($readiness->check($company) as $check) {
                $mark = ['ok' => 'OK  ', 'warn' => 'WARN', 'fail' => 'FAIL'][$check['status']];
                $this->line(sprintf('  [%s] %s — %s', $mark, $check['title'], $check['detail']));
                $failures += $check['status'] === 'fail' ? 1 : 0;
            }
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
