<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Contracts\Foundation\Application;

/**
 * Small helper that centralises cache keys, store resolution and the
 * remember/forget logic used to cache secrets fetched from AWS Secrets Manager.
 *
 * It is shared between {@see SecretsServiceProvider} (which reads through the
 * cache) and {@see \Paeire\LaravelSecretsManager\Console\RefreshSecretsCommand}
 * (which clears it), so both always agree on keys and stores.
 */
class SecretsCache
{
    public function __construct(protected Application $app)
    {
    }

    /**
     * Cache key for the general ("full config") secret.
     */
    public static function fullKey(string $secretId): string
    {
        return "laravel-secrets:full:{$secretId}";
    }

    /**
     * Cache key for the RDS rotation secret.
     */
    public static function rdsKey(string $secretId): string
    {
        return "laravel-secrets:rds:{$secretId}";
    }

    /**
     * Return the secret through the cache when enabled, otherwise fetch it
     * directly. If the cache is not usable at this point in the boot cycle
     * (it is resolved during register()), it degrades gracefully to a direct
     * fetch so secret loading is never blocked.
     *
     * @param  array{enabled?: bool, store?: string|null, ttl?: int}  $config
     * @param  callable():array<string, mixed>  $fetch
     * @return array<string, mixed>
     */
    public function remember(string $key, array $config, callable $fetch): array
    {
        if (empty($config['enabled'])) {
            return $fetch();
        }

        try {
            return $this->store($config)->remember($key, (int) ($config['ttl'] ?? 0), $fetch);
        } catch (\Throwable $e) {
            return $fetch();
        }
    }

    /**
     * Forget a cached secret so it is re-fetched on the next boot.
     *
     * @param  array{enabled?: bool, store?: string|null, ttl?: int}  $config
     */
    public function forget(string $key, array $config): void
    {
        try {
            $this->store($config)->forget($key);
        } catch (\Throwable $e) {
            // No cache configured (or unreachable): nothing to clear.
        }
    }

    /**
     * @param  array{enabled?: bool, store?: string|null, ttl?: int}  $config
     */
    protected function store(array $config)
    {
        return $this->app->make('cache')->store($config['store'] ?? null);
    }
}
