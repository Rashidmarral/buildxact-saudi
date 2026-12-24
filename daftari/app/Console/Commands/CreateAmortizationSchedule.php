<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\AmortizationSchedule;
use App\Models\AuditLog;
use App\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Command-line twin of Accounting → Amortization schedules → New: spreads a
 * prepaid expense (or deferred revenue) over equal monthly periods and posts
 * every period whose date has already arrived. It goes through the same
 * schedule model and ledger posting as the screen, so entry numbers, the
 * period lock, the audit log and the description on every entry all behave
 * exactly as if the entries had been created in the app — which raw database
 * inserts would not do.
 */
class CreateAmortizationSchedule extends Command
{
    protected $signature = 'amortization:create
        {company : Company id, slug or exact name}
        {balance_account : Code of the prepaid asset account (or the deferred revenue liability account)}
        {target_account : Code of the expense account (or the revenue account) that receives each share}
        {total : Total amount to spread}
        {--title= : Description printed on every journal entry, e.g. "Office rent 2026"}
        {--start= : Date of the first period, e.g. 2026-01-31 (later periods keep the same day, or the last day of shorter months)}
        {--periods=12 : Number of equal monthly periods}
        {--type=prepaid_expense : prepaid_expense or deferred_revenue}
        {--notes= : Optional note kept on the schedule}
        {--force : Create it even if an identical schedule already exists}
        {--apply : Create the schedule and post the periods already due (default is a preview)}';

    protected $description = 'Create a prepaid-expense / deferred-revenue amortization schedule and post its due periods';

    public function handle(): int
    {
        $reference = trim((string) $this->argument('company'));
        $matches = Company::query()
            ->where(fn ($q) => $q->where('slug', $reference)->orWhereRaw('lower(name) = ?', [mb_strtolower($reference)])
                ->when(ctype_digit($reference), fn ($q) => $q->orWhere('id', (int) $reference)))
            ->get();

        if ($matches->isEmpty()) {
            return $this->refuse("No company found for \"{$reference}\".");
        }
        if ($matches->count() > 1) {
            return $this->refuse("More than one company matches \"{$reference}\" ({$matches->map(fn ($c) => "#{$c->id} {$c->name}")->implode(', ')}). Use the company id instead.");
        }
        $company = $matches->first();

        $type = (string) $this->option('type');
        if (! in_array($type, [AmortizationSchedule::TYPE_PREPAID, AmortizationSchedule::TYPE_DEFERRED], true)) {
            return $this->refuse('--type must be prepaid_expense or deferred_revenue.');
        }
        $prepaid = $type === AmortizationSchedule::TYPE_PREPAID;

        $title = trim((string) $this->option('title'));
        if ($title === '') {
            return $this->refuse('--title is required: it is the description printed on every journal entry.');
        }

        $total = $this->argument('total');
        if (! is_numeric($total) || (float) $total < 0.01 || (float) $total > 999999999) {
            return $this->refuse('The total must be a positive number.');
        }

        $periods = $this->option('periods');
        if (! ctype_digit((string) $periods) || (int) $periods < 2 || (int) $periods > 120) {
            return $this->refuse('--periods must be a whole number from 2 to 120.');
        }

        try {
            $start = Carbon::createFromFormat('!Y-m-d', (string) $this->option('start'));
        } catch (\Throwable) {
            $start = null;
        }
        if (! $start || $start->format('Y-m-d') !== (string) $this->option('start')) {
            return $this->refuse('--start is required, as a date like 2026-01-31.');
        }

        $balance = $this->account($company, (string) $this->argument('balance_account'));
        $target = $this->account($company, (string) $this->argument('target_account'));
        if (! $balance || ! $target) {
            return self::FAILURE;
        }

        if ($balance->id === $target->id) {
            return $this->refuse('The two accounts must be different.');
        }
        if ($balance->type !== ($prepaid ? 'asset' : 'liability')) {
            return $this->refuse($prepaid ? "{$balance->code} {$balance->name} is not an asset account — the prepaid balance account must be an asset." : "{$balance->code} {$balance->name} is not a liability account — the deferred revenue account must be a liability.");
        }
        if ($target->type !== ($prepaid ? 'expense' : 'revenue')) {
            return $this->refuse($prepaid ? "{$target->code} {$target->name} is not an expense account — the target account must be an expense." : "{$target->code} {$target->name} is not a revenue account — the target account must be revenue.");
        }

        $grid = AmortizationSchedule::buildGrid((float) $total, (int) $periods, $start);
        $today = now()->toDateString();

        $this->info(sprintf('%s — %s %s over %d periods, from %s', $company->name, $title, number_format((float) $total, 2), $periods, $start->toDateString()));
        $this->line(sprintf('  %s: debit %s %s / credit %s %s', 'Each period', $target->code, $target->name, $balance->code, $balance->name));
        if (! $prepaid) {
            $this->line(sprintf('  Deferred revenue: debit %s %s / credit %s %s', $balance->code, $balance->name, $target->code, $target->name));
        }
        $this->table(['#', 'Entry date', 'Amount', 'Description', ''], array_map(fn (array $row) => [
            $row['period_no'], $row['period_date'], number_format($row['amount'], 2), "{$title} ({$row['period_no']}/{$periods})",
            $row['period_date'] <= $today ? 'posts now' : 'posts automatically on its date',
        ], $grid));

        $duplicate = AmortizationSchedule::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('balance_account_id', $balance->id)->where('target_account_id', $target->id)
            ->where('total_amount', round((float) $total, 2))->where('periods', (int) $periods)->whereDate('start_date', $start->toDateString())
            ->where('status', '!=', 'cancelled')->first();

        if ($duplicate && ! $this->option('force')) {
            return $this->refuse("An identical schedule already exists (#{$duplicate->id} \"{$duplicate->title}\"). Creating it again would post every entry twice. Re-run with --force if that is really what you want.");
        }

        if (! $this->option('apply')) {
            $this->warn('Preview only — nothing was written. Take a database backup, then re-run with --apply.');

            return self::SUCCESS;
        }

        $schedule = DB::transaction(function () use ($company, $type, $title, $total, $start, $periods, $balance, $target, $grid) {
            $schedule = AmortizationSchedule::create([
                'company_id' => $company->id, 'type' => $type, 'title' => $title, 'total_amount' => $total, 'start_date' => $start->toDateString(),
                'periods' => (int) $periods, 'balance_account_id' => $balance->id, 'target_account_id' => $target->id,
                'status' => 'active', 'notes' => $this->option('notes') ?: null,
            ]);
            $schedule->entries()->createMany($grid);

            return $schedule;
        });

        AuditLog::record('amortization_schedule.create', $schedule, __('Created amortization schedule ":title" (:total over :periods months)', [
            'title' => $schedule->title, 'total' => $schedule->total_amount, 'periods' => $schedule->periods,
        ]), null, null, null, $company->id);

        $posted = 0;
        $failed = [];

        foreach ($schedule->entries()->whereNull('posted_at')->whereDate('period_date', '<=', $today)->orderBy('period_no')->get() as $entry) {
            try {
                $schedule->postEntry($entry);
                $posted++;
            } catch (\Throwable $e) {
                // A locked period or a deactivated account: leave the period unposted — the
                // daily amortization:post-due run retries it once that is sorted out.
                $failed[] = "period {$entry->period_no} ({$entry->period_date->toDateString()}): {$e->getMessage()}";
            }
        }

        if ($posted) {
            AuditLog::record('amortization_schedule.post', $schedule, __('Posted :count amortization period(s) for ":title"', ['count' => $posted, 'title' => $schedule->title]), null, null, null, $company->id);
        }

        $this->info("Schedule #{$schedule->id} created. Posted {$posted} period(s) now; ".($schedule->entries()->whereNull('posted_at')->count() - count($failed)).' more will post automatically, each on its own date (the job runs every morning).');

        foreach ($failed as $line) {
            $this->error("Not posted — {$line}");
        }
        if ($failed) {
            $this->warn('The unposted periods stay on the schedule and are retried every morning; they post as soon as the cause is fixed (for example the accounting lock date is moved).');
        }

        return self::SUCCESS;
    }

    private function account(Company $company, string $code): ?Account
    {
        $account = Account::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $code)->first();

        if (! $account) {
            $this->error("No account with code \"{$code}\" in {$company->name}.");

            return null;
        }
        if (! $account->is_active) {
            $this->error("Account {$account->code} {$account->name} is not active.");

            return null;
        }

        return $account;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
