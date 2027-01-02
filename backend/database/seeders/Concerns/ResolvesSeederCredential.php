<?php

namespace Database\Seeders\Concerns;

use RuntimeException;

/**
 * Resolves first-run account credentials for seeders.
 *
 * Development/testing keep convenient defaults so the app can be bootstrapped
 * quickly. Production must NEVER fall back to a known password: the seeder
 * fails loudly when the credential is missing or weak, so a deployment cannot
 * silently create an account with a published default password.
 *
 * Seeders read .env through env(), which is why they must run BEFORE
 * `php artisan optimize` (config caching hides .env from env()). If they are
 * accidentally run after caching, production fails loudly instead of creating
 * a weak account.
 */
trait ResolvesSeederCredential
{
    /** Passwords that have appeared in committed docs/tests and are never acceptable in production. */
    private const KNOWN_WEAK_PASSWORDS = [
        'MarcoPolo#Admin1',
        'MarcoPolo#Cash1',
        'admin123456',
        'password',
        'secret',
        '12345678',
    ];

    /**
     * @param  string  $key  env key, e.g. ADMIN_PASSWORD
     * @param  string  $localDefault  development/testing fallback only
     */
    protected function seededCredential(string $key, string $localDefault): string
    {
        $value = env($key);
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            if (app()->environment('production')) {
                throw new RuntimeException(
                    "{$key} is required when seeding in production. Set it in backend/.env and run seeders before `php artisan optimize`."
                );
            }

            return $localDefault;
        }

        if (app()->environment('production')) {
            if (strlen($value) < 8 || in_array($value, self::KNOWN_WEAK_PASSWORDS, true)) {
                throw new RuntimeException(
                    "{$key} is too weak for production: use at least 8 characters and do not reuse a documented default."
                );
            }
        }

        return $value;
    }
}
