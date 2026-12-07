<?php

namespace App\Console\Commands;

use App\Services\CurrencyService;
use Illuminate\Console\Command;

/**
 * Refresh exchange rates from the configured provider.
 *
 * Scheduled hourly (see routes/console.php). Without --force it runs the
 * idempotent auto-refresh path: a no-op unless automatic refresh is enabled
 * AND the last successful refresh is older than the configured interval. With
 * --force it refreshes immediately regardless of the schedule, so an admin can
 * always pull fresh rates on demand. A provider failure never crashes the run —
 * the last valid saved rate is kept and a clear message is reported.
 */
class RefreshExchangeRates extends Command
{
    protected $signature = 'currency:refresh {--force : Refresh even if automatic refresh is disabled or not due}';

    protected $description = 'Refresh exchange rates from the configured provider';

    public function handle(): int
    {
        $result = $this->option('force')
            ? CurrencyService::refreshFromProvider()
            : CurrencyService::runAutoRefreshIfDue();

        if ($result['success']) {
            $this->info($result['message'].' ('.count($result['rates']).' rates, source: '.$result['source'].')');

            return self::SUCCESS;
        }

        $this->warn($result['message']);

        // A skipped/due-check run is not an error; only a genuine provider
        // failure (an attempted refresh that failed) is reported as failure.
        return ! empty($result['skipped']) ? self::SUCCESS : self::FAILURE;
    }
}
