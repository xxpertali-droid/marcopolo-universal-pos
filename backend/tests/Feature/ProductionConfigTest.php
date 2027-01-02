<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Guards the production-only configuration hardening:
 *  - CORS must not allow localhost/loopback origins in production.
 *  - FORCE_HTTPS and MYSQL_BIN_DIR must be config-backed (env() is unavailable
 *    once `php artisan config:cache` has run).
 *
 * config/cors.php reads APP_ENV directly (config files load before the
 * container's `env` binding exists), so these tests flip the env repository.
 */
class ProductionConfigTest extends TestCase
{
    /**
     * @param  array<string, string>  $overrides  extra env values for the load
     * @return array<string, mixed>
     */
    private function loadConfigForEnv(string $file, string $environment, array $overrides = []): array
    {
        $keys = array_unique(array_merge(['APP_ENV'], array_keys($overrides)));
        $previous = [];

        foreach ($keys as $key) {
            $previous[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        }

        $values = array_merge(['APP_ENV' => $environment], $overrides);
        foreach ($values as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }

        try {
            return require config_path($file.'.php');
        } finally {
            foreach ($previous as $key => [$env, $server, $put]) {
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
                $put === false ? putenv($key) : putenv($key.'='.$put);
            }
        }
    }

    public function test_cors_does_not_allow_localhost_in_production(): void
    {
        $cors = $this->loadConfigForEnv('cors', 'production', [
            'FRONTEND_URL' => 'https://app.example.com',
        ]);

        $this->assertSame([], $cors['allowed_origins_patterns']);
        $this->assertSame(['https://app.example.com'], $cors['allowed_origins']);
    }

    public function test_cors_keeps_localhost_origins_outside_production(): void
    {
        $cors = $this->loadConfigForEnv('cors', 'local');

        $this->assertNotEmpty($cors['allowed_origins_patterns']);
        $this->assertContains('http://localhost:5173', $cors['allowed_origins']);
    }

    public function test_force_https_is_config_backed_and_off_by_default(): void
    {
        $app = require config_path('app.php');

        $this->assertArrayHasKey('force_https', $app);
        $this->assertIsBool($app['force_https']);
        $this->assertFalse($app['force_https']);
    }

    public function test_backup_mysql_binary_override_is_config_backed(): void
    {
        $backup = require config_path('backup.php');

        $this->assertArrayHasKey('mysql_bin_dir', $backup);
    }
}
