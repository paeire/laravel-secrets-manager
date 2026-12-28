<?php

namespace Paeire\LaravelSecretsManager;

use Aws\SecretsManager\SecretsManagerClient;
use Illuminate\Foundation\Console\ConfigCacheCommand as BaseConfigCacheCommand;
use Illuminate\Support\ServiceProvider;
use Paeire\LaravelSecretsManager\Console\ConfigCacheCommand;
use Paeire\LaravelSecretsManager\Console\RefreshSecretsCommand;

class SecretsServiceProvider extends ServiceProvider
{
    private const ORIGINALS = 'LARAVEL_SECRETS_MANAGER_ORIGINALS';

    private static bool $skipSecrets = false;

    private static array $originalEnv = [];

    public static function withoutSecrets(callable $callback): mixed
    {
        self::adoptInheritedEnv();
        $exported = [];

        foreach (self::$originalEnv as $key => $original) {
            $exported[$key] = self::readEnv($key);
            self::writeEnv($key, $original);
        }

        $previous = self::$skipSecrets;
        self::$skipSecrets = true;

        try {
            return $callback();
        } finally {
            self::$skipSecrets = $previous;

            foreach ($exported as $key => $values) {
                self::writeEnv($key, $values);
            }
        }
    }

    public function register(): void
    {
        // Merge defaults FIRST so config('secrets.*') always resolves, whether
        // or not the host app has published config/secrets.php. Reading these
        // flags before merging is what caused secrets to silently not load.
        $this->mergeConfigFrom(__DIR__ . '/../config/secrets.php', 'secrets');

        $this->app->singleton(SecretsCache::class);

        $this->app->extend(
            BaseConfigCacheCommand::class,
            fn ($command, $app) => new ConfigCacheCommand($app['files'])
        );

        if (self::$skipSecrets || $this->isCachingConfig()) {
            return;
        }

        if (config('secrets.full_config')) {
            $this->loadFullConfig();
        }

        if (config('secrets.rds_rotation')) {
            $this->loadRdsRotation();
        }
    }

    protected function isCachingConfig(): bool
    {
        return $this->app->runningInConsole()
            && in_array($this->commandName(), ['config:cache', 'optimize'], true);
    }

    private function commandName(): ?string
    {
        foreach (array_slice($_SERVER['argv'] ?? [], 1) as $argument) {
            if (! str_starts_with($argument, '-')) {
                return $argument;
            }
        }

        return null;
    }

    /**
     * Load the general secret. Each key is applied to the config repository;
     * flat names (e.g. "RECAPTCHA_SECRET_LOG_KEY") are also exported to the
     * process environment, so they work via env() too.
     */
    protected function loadFullConfig(): void
    {
        try {
            $secretId = config('secrets.secret_id');

            $secrets = $this->cache()->remember(
                SecretsCache::fullKey($secretId),
                config('secrets.cache', []),
                fn () => $this->fetchSecret($secretId)
            );

            foreach ($secrets as $key => $value) {
                config()->set($key, $value);
                $this->exportEnv($key, $value);
            }
        } catch (\Throwable $e) {
            $this->handleFailure('full config', $e);
        }
    }

    /**
     * Mirror a scalar secret value into the process environment so it is
     * reachable through env(), not only config(). Config paths (dotted keys)
     * and structured (array) values are left to config() only.
     */
    protected function exportEnv(string $key, #[\SensitiveParameter] mixed $value): void
    {
        if (is_array($value) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key)) {
            return;
        }

        $string = match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_null($value) => '',
            default => (string) $value,
        };

        if ($key === self::ORIGINALS) {
            return;
        }

        self::adoptInheritedEnv();
        self::$originalEnv[$key] ??= self::readEnv($key);
        self::writeEnv($key, [$string, $string, $string]);
        self::shareOriginalEnv();
    }

    private static function shareOriginalEnv(): void
    {
        $originals = json_encode(
            array_map(fn ($values) => $values[0] ?? $values[1] ?? $values[2], self::$originalEnv),
            JSON_INVALID_UTF8_SUBSTITUTE
        );

        self::writeEnv(self::ORIGINALS, [$originals, $originals, $originals]);
    }

    private static function adoptInheritedEnv(): void
    {
        $originals = json_decode((string) getenv(self::ORIGINALS), true);

        foreach (is_array($originals) ? $originals : [] as $key => $value) {
            self::$originalEnv[$key] ??= [$value, $value, $value];
        }
    }

    private static function readEnv(string $key): array
    {
        $value = getenv($key);

        return [$value === false ? null : $value, $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
    }

    private static function writeEnv(string $key, array $values): void
    {
        [$process, $env, $server] = $values;

        putenv($process === null ? $key : "{$key}={$process}");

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

    /**
     * Load an AWS RDS rotation secret and map its standard keys onto the mysql
     * connection. Iterating over the map (not the secret) fixes the port
     * mapping and safely ignores extra keys AWS may include (dbname, engine,
     * dbClusterIdentifier, dbInstanceIdentifier, ...).
     */
    protected function loadRdsRotation(): void
    {
        $map = [
            'username' => 'database.connections.mysql.username',
            'password' => 'database.connections.mysql.password',
            'host'     => 'database.connections.mysql.host',
            'port'     => 'database.connections.mysql.port',
        ];

        try {
            $secretId = config('secrets.rds_secret_id');

            $secret = $this->cache()->remember(
                SecretsCache::rdsKey($secretId),
                config('secrets.rds_cache', []),
                fn () => $this->fetchSecret($secretId)
            );

            foreach ($map as $key => $path) {
                if (array_key_exists($key, $secret)) {
                    config()->set($path, $secret[$key]);
                }
            }

            if (config('secrets.rds_read_write')) {
                $host = config('database.connections.mysql.host');
                config()->set('database.connections.mysql.read.host', $host);
                config()->set('database.connections.mysql.write.host', $host);
            }
        } catch (\Throwable $e) {
            $this->handleFailure('RDS rotation', $e);
        }
    }

    /**
     * Fetch and decode a secret from AWS Secrets Manager.
     *
     * @return array<string, mixed>
     */
    protected function fetchSecret(string $secretId): array
    {
        $result = $this->makeClient()->getSecretValue([
            'SecretId' => $secretId,
        ]);

        $secret = json_decode($result['SecretString'] ?? '', true);

        if (! is_array($secret) || $secret === []) {
            throw new \UnexpectedValueException("Secret [{$secretId}] is not a non-empty JSON object.");
        }

        return $secret;
    }

    /**
     * Build the AWS client. If a SecretsManagerClient is bound in the container
     * it is used instead, which lets consumers supply a preconfigured client
     * and lets tests inject a mock.
     */
    protected function makeClient(): SecretsManagerClient
    {
        if ($this->app->bound(SecretsManagerClient::class)) {
            return $this->app->make(SecretsManagerClient::class);
        }

        return new SecretsManagerClient([
            'region'  => config('secrets.region', 'us-east-1'),
            'version' => 'latest',
        ]);
    }

    protected function cache(): SecretsCache
    {
        return $this->app->make(SecretsCache::class);
    }

    /**
     * Log a load failure WITHOUT leaking secret values, and optionally re-throw
     * so apps that require secrets can fail fast.
     */
    protected function handleFailure(string $context, \Throwable $e): void
    {
        error_log("[laravel-secrets-manager] Failed to load {$context}: {$e->getMessage()}");

        if (config('secrets.throw_on_failure', false)) {
            throw $e;
        }
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/secrets.php' => config_path('secrets.php'),
        ], ['config', 'secrets-config']);

        if ($this->app->runningInConsole()) {
            $this->commands([RefreshSecretsCommand::class]);
        }
    }
}
