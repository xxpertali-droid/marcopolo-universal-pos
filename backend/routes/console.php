<?php

use App\Services\BackupService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automatic backups (Asia/Karachi, per the product spec). Each fires only when
// its own schedule kind is enabled (backup_{kind}_enabled); the backup then
// self-verifies and retention prunes old copies, never the latest successful or
// manual ones. Run with: `php artisan schedule:run` (cron: every minute) or
// `php artisan schedule:work`.
Schedule::call(fn () => app(BackupService::class)->runScheduledIfDue('daily'))->dailyAt('02:00')->timezone('Asia/Karachi');
Schedule::call(fn () => app(BackupService::class)->runScheduledIfDue('weekly'))->weeklyOn(0, '03:00')->timezone('Asia/Karachi');
Schedule::call(fn () => app(BackupService::class)->runScheduledIfDue('monthly'))->monthlyOn(1, '04:00')->timezone('Asia/Karachi');

// Apply the retention policy daily (prune expired per-kind backups, keeping the
// latest successful + all manual backups).
Schedule::call(fn () => app(BackupService::class)->cleanup())->dailyAt('03:30')->timezone('Asia/Karachi');

// Automatic exchange-rate refresh. Runs hourly but only fetches when automatic
// refresh is enabled AND the configured interval (default 24h) has elapsed —
// the currency:refresh command is idempotent, so the scheduler never hammers
// the provider and a failure never crashes the run (the last valid rate is
// kept). Override the interval via the Currency settings. Run with:
// `php artisan schedule:run` (cron: every minute) or `php artisan schedule:work`.
Schedule::command('currency:refresh')->hourly();

// Automatic business alerts (Asia/Karachi). Idempotent + deduped, so running
// them frequently never spams a user: a given subject fires once per period.
// Run with `php artisan schedule:run` (cron: every minute) or
// `php artisan schedule:work`.
Schedule::command('reminders:overdue')->hourly();
Schedule::command('alerts:vertical')->dailyAt('08:00')->timezone('Asia/Karachi');
// End-of-day closing summary for admins (paid sales, expenses, net, per-branch).
Schedule::command('closing:daily')->dailyAt('22:00')->timezone('Asia/Karachi');
// Recurring-invoice generation (GENERAL vertical). Idempotent: a schedule only
// generates once per period (next_run_date is advanced on success), so running
// it frequently never double-bills. Run with `php artisan schedule:run`.
Schedule::command('recurring:run')->hourly();
