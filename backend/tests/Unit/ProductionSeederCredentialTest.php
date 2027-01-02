<?php

namespace Tests\Unit;

use Database\Seeders\Concerns\ResolvesSeederCredential;
use RuntimeException;
use Tests\TestCase;

class ProductionSeederCredentialTest extends TestCase
{
    private function helper(): object
    {
        return new class
        {
            use ResolvesSeederCredential;

            public function resolve(string $key, string $localDefault): string
            {
                return $this->seededCredential($key, $localDefault);
            }
        };
    }

    /**
     * @param  array<string, string>  $values
     */
    private function withEnv(array $values, callable $callback): mixed
    {
        $previous = [];
        foreach ($values as $key => $value) {
            $previous[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            return $callback();
        } finally {
            foreach ($previous as $key => [$env, $server]) {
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
            }
        }
    }

    public function test_local_environment_keeps_the_convenience_default(): void
    {
        $this->app['env'] = 'local';

        $this->assertSame(
            'dev-default',
            $this->helper()->resolve('MARCOPOLO_TEST_UNSET_PASSWORD', 'dev-default')
        );
    }

    public function test_production_refuses_a_missing_password(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MARCOPOLO_TEST_UNSET_PASSWORD is required');

        $this->helper()->resolve('MARCOPOLO_TEST_UNSET_PASSWORD', 'dev-default');
    }

    public function test_production_refuses_a_known_weak_password(): void
    {
        $this->app['env'] = 'production';

        $this->withEnv(['MARCOPOLO_TEST_WEAK_PASSWORD' => 'MarcoPolo#Admin1'], function () {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('too weak for production');

            $this->helper()->resolve('MARCOPOLO_TEST_WEAK_PASSWORD', 'dev-default');
        });
    }

    public function test_production_accepts_a_strong_password(): void
    {
        $this->app['env'] = 'production';

        $resolved = $this->withEnv(
            ['MARCOPOLO_TEST_STRONG_PASSWORD' => 'Str0ng-Pr0d-Pass!'],
            fn () => $this->helper()->resolve('MARCOPOLO_TEST_STRONG_PASSWORD', 'dev-default')
        );

        $this->assertSame('Str0ng-Pr0d-Pass!', $resolved);
    }
}
