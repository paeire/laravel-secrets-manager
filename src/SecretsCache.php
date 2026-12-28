<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Encryption\Encrypter;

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
     * directly. Entries are encrypted with the application key. If the key or
     * the cache is not usable at this point in the boot cycle (it is resolved
     * during register()), it degrades gracefully to a direct fetch so secret
     * loading is never blocked.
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

        $encrypter = $this->encrypter();

        if ($encrypter === null) {
            return $fetch();
        }

        $cached = $this->read($key, $config, $encrypter);

        if ($cached !== null) {
            return $cached;
        }

        $secret = $fetch();

        try {
            $payload = json_encode(['key' => $key, 'secret' => $secret], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $this->store($config)->put($key, $encrypter->encryptString($payload), (int) ($config['ttl'] ?? 0));
        } catch (\Throwable $e) {
            return $secret;
        }

        return $secret;
    }

    protected function read(string $key, array $config, Encrypter $encrypter): ?array
    {
        try {
            $payload = $this->store($config)->get($key);

            if (! is_string($payload)) {
                return null;
            }

            $entry = json_decode($encrypter->decryptString($payload), true);

            return ($entry['key'] ?? null) === $key && is_array($entry['secret'] ?? null) ? $entry['secret'] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function encrypter(): ?Encrypter
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7));
        }

        $cipher = config('app.cipher') ?? 'AES-256-CBC';

        if (! Encrypter::supported($key, $cipher)) {
            return null;
        }

        return new Encrypter(
            hash_hkdf('sha256', $key, strlen($key), 'paeire/laravel-secrets-manager cache'),
            $cipher
        );
    }

    /**
     * Forget a cached secret so it is re-fetched on the next boot. Returns
     * false when caching is enabled but the store could not be cleared.
     *
     * @param  array{enabled?: bool, store?: string|null, ttl?: int}  $config
     */
    public function forget(string $key, array $config): bool
    {
        try {
            $this->store($config)->forget($key);

            return true;
        } catch (\Throwable $e) {
            return empty($config['enabled']);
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
