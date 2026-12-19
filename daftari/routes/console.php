<?php

use App\Models\Setting;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Touches a timestamp every minute the scheduler actually runs — the only
// way the Super Admin "System Health" card can tell "the server's cron
// entry is invoking schedule:run" apart from "it was never configured".
Schedule::call(fn () => Setting::set('system_scheduler_heartbeat_at', now()->toDateTimeString()))->everyMinute();

// Security audit finding M-10: only backup:run used withoutOverlapping().
// Every command below either creates records (recurring invoices/
// expenses/journal entries, ZATCA submissions) or mutates state
// (subscription lifecycle, depreciation postings) — an overrunning
// invocation still on the same schedule's next tick would otherwise
// duplicate whatever it creates or posts, not just waste work.
Schedule::command('zatca:sync-invoices --frequency=hourly')->hourly()->withoutOverlapping();
Schedule::command('zatca:sync-invoices --frequency=daily')->daily()->withoutOverlapping();
Schedule::command('zatca:sync-invoices --frequency=weekly')->weekly()->withoutOverlapping();
Schedule::command('zatca:sync-invoices --frequency=instant')->hourlyAt(25)->withoutOverlapping();
Schedule::command('zatca:send-certificate-expiry-reminders')->dailyAt('07:50')->withoutOverlapping();

Schedule::command('invoices:send-overdue-reminders')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('exchange-rates:fetch')->dailyAt('06:10')->withoutOverlapping();
Schedule::command('invoices:send-due-reminders')->dailyAt('07:50')->withoutOverlapping();
Schedule::command('invoices:apply-late-fees')->dailyAt('08:10')->withoutOverlapping();
Schedule::command('inventory:snapshot')->dailyAt('23:55')->withoutOverlapping();
Schedule::command('quotations:expire')->dailyAt('00:15')->withoutOverlapping();
Schedule::command('quotations:send-expiry-reminders')->dailyAt('07:40')->withoutOverlapping();
Schedule::command('contracts:send-renewal-reminders')->dailyAt('07:45')->withoutOverlapping();
Schedule::command('invoices:generate-recurring')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('expenses:generate-recurring')->dailyAt('06:15')->withoutOverlapping();
Schedule::command('bills:generate-recurring')->dailyAt('06:18')->withoutOverlapping();
Schedule::command('vouchers:generate-recurring')->dailyAt('06:22')->withoutOverlapping();
Schedule::command('bills:send-due-reminders')->dailyAt('07:40')->withoutOverlapping();
Schedule::command('vat:send-filing-reminders')->dailyAt('07:20')->withoutOverlapping();
Schedule::command('employees:send-document-expiry-reminders')->dailyAt('07:35')->withoutOverlapping();
Schedule::command('cheques:send-due-reminders')->dailyAt('07:45')->withoutOverlapping();
Schedule::command('reports:send-scheduled')->dailyAt('06:20')->withoutOverlapping();
Schedule::command('budgets:send-alerts')->dailyAt('07:50')->withoutOverlapping();
Schedule::command('journals:generate-recurring')->dailyAt('06:20')->withoutOverlapping();
Schedule::command('journals:post-auto-reversals')->dailyAt('06:25')->withoutOverlapping();
Schedule::command('amortization:post-due')->dailyAt('06:30')->withoutOverlapping();
Schedule::command('subscriptions:send-expiring-reminders')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('subscriptions:expire-cancelled')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('subscriptions:run-lifecycle-rules')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('assets:run-depreciation')->monthlyOn(1, '02:00')->withoutOverlapping();
Schedule::command('financial-statements:send-monthly')->monthlyOn(1, '04:00')->withoutOverlapping();
Schedule::command('fx:send-revaluation-reminders')->monthlyOn(1, '04:30')->withoutOverlapping();
Schedule::command('inventory:check-low-stock')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('bank:check-low-balances')->dailyAt('07:10')->withoutOverlapping();
Schedule::command('machinery:send-expiry-reminders')->dailyAt('07:15')->withoutOverlapping();
Schedule::command('lots:send-expiry-reminders')->dailyAt('07:20')->withoutOverlapping();
Schedule::command('company-documents:send-expiry-reminders')->dailyAt('07:20')->withoutOverlapping();
Schedule::command('audit:detect-anomalies')->dailyAt('07:30')->withoutOverlapping();
Schedule::command('backup:run')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('statements:send-scheduled')->dailyAt('08:10')->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [\App\Models\EmailLog::class]])->dailyAt('03:30')->withoutOverlapping();
