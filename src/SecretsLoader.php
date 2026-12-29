<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Contracts\Foundation\Application;

class SecretsLoader
{
    private const RDS_KEYS = ['username', 'password', 'host', 'port'];

    private array $fetched = [];

    private array $outages = [];

    public function __construct(protected Application $app, protected SecretsCache $cache)
    {
    }

    public function load(bool $neverThrow = false): void
    {
        try {
            if (config('secrets.full_config')) {
                $this->loadGeneral($neverThrow);
            }

            if (config('secrets.parameter_store')) {
                $this->loadParameters($neverThrow);
            }

            if (config('secrets.rds_rotation')) {
                $this->loadDatabases($neverThrow);
            }
        } finally {
            $this->fetched = [];
            $this->outages = [];
        }
    }

    public function generalSecretIds(): array
    {
        return $this->parseList(config('secrets.secret_id'))
            ?: throw new \InvalidArgumentException('AWS_SECRET_ID is empty.');
    }

    public function parameterPaths(): array
    {
        $paths = $this->parseList(config('secrets.parameter_store_path'))
            ?: throw new \InvalidArgumentException('PARAMETER_STORE_PATH is empty.');

        return array_values(array_unique(array_map(fn ($path) => '/'.trim($path, '/'), $paths)));
    }

    public function databaseSecretIds(): array
    {
        $secrets = config('secrets.rds_secrets');

        if ($secrets === null || $secrets === '' || $secrets === []) {
            return ['mysql' => (string) config('secrets.rds_secret_id')];
        }

        if (! is_array($secrets)) {
            $secrets = $this->parsePairs((string) $secrets);
        }

        foreach ($secrets as $connection => $secretId) {
            if (! is_string($connection) || ! is_string($secretId) || $connection === '' || $secretId === '') {
                throw new \InvalidArgumentException('RDS_SECRETS must look like "connection=secret-id,other=other-id".');
            }
        }

        return $secrets;
    }

    public function databasePaths(string $connection, #[\SensitiveParameter] array $values): array
    {
        $this->assertConnectionExists($connection);

        $paths = [];

        foreach (self::RDS_KEYS as $key) {
            if (array_key_exists($key, $values)) {
                $paths["database.connections.{$connection}.{$key}"] = $values[$key];
            }
        }

        return $paths;
    }

    protected function loadGeneral(bool $neverThrow): void
    {
        $secretIds = $this->attempt('full config', $neverThrow, false, fn () => $this->generalSecretIds());

        foreach ($secretIds ?? [] as $secretId) {
            $this->attempt("full config [{$secretId}]", $neverThrow, false, function () use ($secretId) {
                $this->apply($this->values(
                    SecretSource::class,
                    $secretId,
                    SecretsCache::fullKey($secretId),
                    config('secrets.cache', [])
                ));
            });
        }
    }

    protected function loadParameters(bool $neverThrow): void
    {
        $required = (bool) config('secrets.parameter_store_required', true);
        $paths = $this->attempt('Parameter Store', $neverThrow, $required, fn () => $this->parameterPaths());

        foreach ($paths ?? [] as $path) {
            $this->attempt("Parameter Store [{$path}]", $neverThrow, $required, function () use ($path) {
                $values = $this->values(
                    ParameterStoreSource::class,
                    $path,
                    SecretsCache::parametersKey($path),
                    config('secrets.cache', [])
                );

                config()->set($this->app->make(ConfigFiles::class)->resolve(ExportedEnv::strings($values)));
                config()->set($values);
            });
        }
    }

    protected function apply(#[\SensitiveParameter] array $values): void
    {
        foreach ($values as $key => $value) {
            config()->set($key, $value);
            ExportedEnv::export((string) $key, $value);
        }
    }

    protected function loadDatabases(bool $neverThrow): void
    {
        $secretIds = $this->attempt('RDS rotation', $neverThrow, false, fn () => $this->databaseSecretIds());

        foreach ($secretIds ?? [] as $connection => $secretId) {
            $this->attempt("RDS rotation [{$connection}]", $neverThrow, false, function () use ($connection, $secretId) {
                $values = $this->values(
                    SecretSource::class,
                    $secretId,
                    SecretsCache::rdsKey($secretId),
                    config('secrets.rds_cache', [])
                );

                config()->set($this->databasePaths($connection, $values));

                if (config('secrets.rds_read_write')) {
                    $host = config("database.connections.{$connection}.host");
                    config()->set("database.connections.{$connection}.read.host", $host);
                    config()->set("database.connections.{$connection}.write.host", $host);
                }
            });
        }
    }

    protected function values(string $sourceClass, string $secretId, string $cacheKey, array $cacheConfig): array
    {
        $source = $this->app->make($sourceClass);

        if ($source instanceof FakeSecretSource) {
            return $source->get($secretId)->values;
        }

        return $this->cache->remember($cacheKey, $cacheConfig, fn () => $this->fetch($source, $secretId));
    }

    protected function fetch(SecretSource $source, string $secretId): array
    {
        $service = $source::class;

        if (isset($this->fetched[$service][$secretId])) {
            return $this->fetched[$service][$secretId];
        }

        if (isset($this->outages[$service])) {
            throw $this->outages[$service];
        }

        try {
            return $this->fetched[$service][$secretId] = $source->get($secretId)->values;
        } catch (\Throwable $e) {
            if (AwsSecretSource::isOutage($e)) {
                $this->outages[$service] = $e;
            }

            throw $e;
        }
    }

    protected function assertConnectionExists(string $connection): void
    {
        if (config('secrets.rds_secrets') && ! is_array(config("database.connections.{$connection}"))) {
            throw new \InvalidArgumentException("Database connection [{$connection}] is not defined.");
        }
    }

    private function parseList(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_unique(array_filter(array_map('trim', $items), fn ($item) => $item !== '')));
    }

    private function parsePairs(string $pairs): array
    {
        $secrets = [];

        foreach (array_filter(array_map('trim', explode(',', $pairs)), fn ($pair) => $pair !== '') as $pair) {
            [$connection, $secretId] = array_map('trim', explode('=', $pair, 2)) + ['', ''];
            $secrets[$connection] = $secretId;
        }

        return $secrets;
    }

    private function attempt(string $context, bool $neverThrow, bool $required, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            error_log("[laravel-secrets-manager] Failed to load {$context}: {$e->getMessage()}");

            if (! $neverThrow && ($required || config('secrets.throw_on_failure', false))) {
                throw $e;
            }

            return null;
        }
    }
}
