<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Paeire\LaravelSecretsManager\Console\ConfigCacheCommand;
use Paeire\LaravelSecretsManager\Tests\Fakes\FakeSecretsServiceProvider;

class SecretsServiceProviderTest extends TestCase
{
    public function test_defaults_are_merged_so_flags_resolve_without_publishing(): void
    {
        $this->assertNull(config('secrets'));

        $this->registerSecrets();

        // mergeConfigFrom runs first, so the config is populated and flags
        // resolve to their defaults even when the app never published the file.
        $this->assertIsArray(config('secrets'));
        $this->assertFalse(config('secrets.full_config'));
        $this->assertSame('laravel-prod-secrets', config('secrets.rds_secret_id'));
    }

    public function test_env_flag_drives_loading_when_config_not_published(): void
    {
        // Regression for the ordering bug: with the merge happening last, this
        // env-driven flag was read as null and secrets never loaded.
        $this->withEnv('FULL_CONFIG', 'true', function () {
            FakeSecretsServiceProvider::$secrets = [
                'laravel-prod-secrets' => ['app.name' => 'FromSecret'],
            ];

            $this->registerSecrets();

            $this->assertSame('FromSecret', config('app.name'));
        });
    }

    public function test_full_config_sets_config_paths(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => [
                'database.connections.mysql.host' => '10.0.0.1',
                'services.stripe.key' => 'sk_test_123',
            ],
        ];

        $this->registerSecrets();

        $this->assertSame('10.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame('sk_test_123', config('services.stripe.key'));
    }

    public function test_full_config_values_are_available_via_env(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => [
                'RECAPTCHA_SECRET_LOG_KEY' => 'recaptcha-value',
            ],
        ];

        try {
            $this->registerSecrets();

            // Reachable through both config() and env().
            $this->assertSame('recaptcha-value', config('RECAPTCHA_SECRET_LOG_KEY'));
            $this->assertSame('recaptcha-value', env('RECAPTCHA_SECRET_LOG_KEY'));
            $this->assertSame('recaptcha-value', getenv('RECAPTCHA_SECRET_LOG_KEY'));
        } finally {
            putenv('RECAPTCHA_SECRET_LOG_KEY');
            unset($_ENV['RECAPTCHA_SECRET_LOG_KEY'], $_SERVER['RECAPTCHA_SECRET_LOG_KEY']);
        }
    }

    public function test_rds_rotation_maps_standard_keys_and_ignores_extras(): void
    {
        config()->set('secrets.rds_rotation', true);
        config()->set('secrets.rds_secret_id', 'rds-secret');

        FakeSecretsServiceProvider::$secrets = [
            'rds-secret' => [
                'username' => 'admin',
                'password' => 'sekret',
                'host' => 'db.internal',
                'port' => 3307,
                // Extra keys AWS may include — must be ignored, not written.
                'engine' => 'mysql',
                'dbname' => 'app',
                'dbClusterIdentifier' => 'cluster-1',
            ],
        ];

        $this->registerSecrets();

        $this->assertSame('admin', config('database.connections.mysql.username'));
        $this->assertSame('sekret', config('database.connections.mysql.password'));
        $this->assertSame('db.internal', config('database.connections.mysql.host'));
        $this->assertSame(3307, config('database.connections.mysql.port'));

        $this->assertNull(config('engine'));
        $this->assertNull(config('dbname'));
        $this->assertNull(config('dbClusterIdentifier'));
        $this->assertNull(config('port'));
    }

    public function test_rds_read_write_mirrors_host(): void
    {
        config()->set('secrets.rds_rotation', true);
        config()->set('secrets.rds_read_write', true);
        config()->set('secrets.rds_secret_id', 'rds-secret');

        FakeSecretsServiceProvider::$secrets = [
            'rds-secret' => ['host' => 'db.internal'],
        ];

        $this->registerSecrets();

        $this->assertSame('db.internal', config('database.connections.mysql.read.host'));
        $this->assertSame('db.internal', config('database.connections.mysql.write.host'));
    }

    public function test_failure_is_swallowed_by_default(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => new \RuntimeException('boom'),
        ];

        $this->registerSecrets();

        $this->assertTrue(true); // reached here without throwing
    }

    public function test_failure_is_rethrown_when_configured(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');
        config()->set('secrets.throw_on_failure', true);

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => new \RuntimeException('boom'),
        ];

        $this->expectException(\RuntimeException::class);

        $this->registerSecrets();
    }

    public function test_general_secrets_are_cached_between_boots(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');
        config()->set('secrets.cache', ['enabled' => true, 'store' => 'array', 'ttl' => 300]);

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => ['app.name' => 'Cached'],
        ];

        $this->registerSecrets();
        $this->registerSecrets();

        $this->assertSame(1, FakeSecretsServiceProvider::$fetchCount);
        $this->assertSame('Cached', config('app.name'));
    }

    public function test_rds_secrets_are_not_cached_by_default(): void
    {
        config()->set('secrets.rds_rotation', true);
        config()->set('secrets.rds_secret_id', 'rds-secret');

        FakeSecretsServiceProvider::$secrets = [
            'rds-secret' => ['password' => 'p1'],
        ];

        $this->registerSecrets();
        $this->registerSecrets();

        // rds_cache defaults to disabled: rotation must always re-fetch.
        $this->assertSame(2, FakeSecretsServiceProvider::$fetchCount);
    }

    public function test_config_cache_does_not_load_secrets(): void
    {
        $this->assertCommandSkipsSecrets('config:cache');
    }

    public function test_optimize_does_not_load_secrets(): void
    {
        $this->assertCommandSkipsSecrets('optimize');
    }

    public function test_an_argument_named_like_the_command_does_not_skip_secrets(): void
    {
        $this->registerSecretsDuring('queue:work', 'optimize');

        $this->assertSame('sk_test_123', config('services.stripe.key'));
    }

    public function test_other_commands_still_load_secrets(): void
    {
        $this->registerSecretsDuring('optimize:clear');

        $this->assertSame('sk_test_123', config('services.stripe.key'));
        $this->assertSame('sekret', config('database.connections.mysql.password'));
        $this->assertSame(2, FakeSecretsServiceProvider::$fetchCount);
    }

    protected function assertCommandSkipsSecrets(string $command): void
    {
        $password = config('database.connections.mysql.password');

        $this->registerSecretsDuring($command);

        $this->assertNull(config('services.stripe.key'));
        $this->assertSame($password, config('database.connections.mysql.password'));
        $this->assertSame(0, FakeSecretsServiceProvider::$fetchCount);
        $this->assertTrue(config('secrets.full_config'));
        $this->assertTrue(config('secrets.rds_rotation'));
    }

    protected function registerSecretsDuring(string ...$arguments): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');
        config()->set('secrets.rds_rotation', true);
        config()->set('secrets.rds_secret_id', 'rds-secret');

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => ['services.stripe.key' => 'sk_test_123'],
            'rds-secret' => ['password' => 'sekret'],
        ];

        $argv = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', ...$arguments];

        try {
            $this->registerSecrets();
        } finally {
            $_SERVER['argv'] = $argv;
        }
    }

    public function test_config_cache_called_from_code_does_not_write_secrets(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => ['PROGRAMMATIC_SECRET' => 'sekret'],
        ];

        try {
            $this->registerSecrets();
            $command = $this->app->make(\Illuminate\Foundation\Console\ConfigCacheCommand::class);

            $this->assertInstanceOf(ConfigCacheCommand::class, $command);

            FakeSecretsServiceProvider::withoutSecrets(function () {
                $this->assertNull(env('PROGRAMMATIC_SECRET'));
                $this->assertFalse(getenv('PROGRAMMATIC_SECRET'));

                config()->set('PROGRAMMATIC_SECRET', null);
                $this->registerSecrets();

                $this->assertNull(config('PROGRAMMATIC_SECRET'));
            });

            $this->assertSame('sekret', env('PROGRAMMATIC_SECRET'));
            $this->assertSame('sekret', getenv('PROGRAMMATIC_SECRET'));
            $this->assertSame(1, FakeSecretsServiceProvider::$fetchCount);
        } finally {
            putenv('PROGRAMMATIC_SECRET');
            unset($_ENV['PROGRAMMATIC_SECRET'], $_SERVER['PROGRAMMATIC_SECRET']);
        }
    }

    /**
     * Temporarily set an environment variable that Laravel's env() helper reads.
     */
    protected function withEnv(string $key, string $value, callable $callback): void
    {
        $previousEnv = $_ENV[$key] ?? null;
        $previousServer = $_SERVER[$key] ?? null;

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;

        try {
            $callback();
        } finally {
            putenv($key);
            if ($previousEnv === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $previousEnv;
            }
            if ($previousServer === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previousServer;
            }
        }
    }
}
