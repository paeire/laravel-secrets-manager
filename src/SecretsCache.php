<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as RepositoryContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Redis\RedisServiceProvider;
use Illuminate\Support\Carbon;

class SecretsCache
{
    private const DEFAULT_STALE = 86400;

    private const RETRY_AFTER_OUTAGE = 30;

    private const RETRY_WITHOUT_COPY = 10;

    public function __construct(protected Application $app)
    {
    }

    public static function fullKey(string $secretId): string
    {
        return "laravel-secrets:v2:full:{$secretId}";
    }

    public static function parametersKey(string $path): string
    {
        return "laravel-secrets:v2:parameters:{$path}";
    }

    public static function rdsKey(string $secretId): string
    {
        return "laravel-secrets:v2:rds:{$secretId}";
    }

    public function remember(string $key, array $config, callable $fetch): array
    {
        if (empty($config['enabled'])) {
            return $fetch();
        }

        $encrypter = $this->encrypter();

        if ($encrypter === null) {
            error_log('[laravel-secrets-manager] Secrets are not cached: APP_KEY is missing or not valid in the environment.');

            return $fetch();
        }

        try {
            $store = $this->store($config);
        } catch (\Throwable $e) {
            error_log("[laravel-secrets-manager] Secrets cache is not usable: {$e->getMessage()}");

            return $fetch();
        }

        $entry = $this->read($store, $key, $encrypter);
        $now = Carbon::now()->getTimestamp();

        if ($entry !== null && $entry['fresh_until'] > $now) {
            return $entry['secret'] ?? throw new SecretsUnavailableException(
                'AWS was not available a moment ago. It will be tried again in a few seconds.'
            );
        }

        try {
            $secret = $fetch();
        } catch (\Throwable $e) {
            if (! AwsSecretSource::isOutage($e)) {
                throw $e;
            }

            if (! isset($entry['secret']) || $entry['expires_at'] <= $now) {
                $latest = $this->read($store, $key, $encrypter);

                if (isset($latest['secret']) && $latest['expires_at'] > $now) {
                    return $latest['secret'];
                }

                $this->write($store, $key, $encrypter, [
                    'secret' => null,
                    'fetched_at' => $now,
                    'fresh_until' => $now + self::RETRY_WITHOUT_COPY,
                    'expires_at' => $now + self::RETRY_WITHOUT_COPY,
                ]);

                throw $e;
            }

            $age = $now - $entry['fetched_at'];
            error_log("[laravel-secrets-manager] AWS is not available, using the copy of [{$key}] from {$age} seconds ago: {$e->getMessage()}");

            $this->write($store, $key, $encrypter, array_merge($entry, [
                'fresh_until' => min($now + self::RETRY_AFTER_OUTAGE, $entry['expires_at']),
            ]));

            return $entry['secret'];
        }

        $freshUntil = $now + max(0, (int) ($config['ttl'] ?? 0));

        $this->write($store, $key, $encrypter, [
            'secret' => $secret,
            'fetched_at' => $now,
            'fresh_until' => $freshUntil,
            'expires_at' => $freshUntil + max(0, (int) ($config['stale'] ?? self::DEFAULT_STALE)),
        ]);

        return $secret;
    }

    public function forgetFiles(): bool
    {
        $files = new Filesystem();
        $files->deleteDirectory($this->directory());

        return ! $files->isDirectory($this->directory());
    }

    public function forget(string $key, array $config): bool
    {
        try {
            $store = $this->store($config);
            $store->forget($key);

            return $store->get($key) === null || empty($config['enabled']);
        } catch (\Throwable $e) {
            return empty($config['enabled']);
        }
    }

    protected function read(RepositoryContract $store, string $key, Encrypter $encrypter): ?array
    {
        try {
            $payload = $store->get($key);
            $entry = is_string($payload) ? json_decode($encrypter->decryptString($payload), true) : null;
        } catch (\Throwable $e) {
            return null;
        }

        if (! is_array($entry) || ($entry['key'] ?? null) !== $key || ! array_key_exists('secret', $entry)) {
            return null;
        }

        foreach (['fetched_at', 'fresh_until', 'expires_at'] as $time) {
            if (! is_int($entry[$time] ?? null)) {
                return null;
            }
        }

        return $entry['secret'] === null || is_array($entry['secret']) ? $entry : null;
    }

    protected function write(
        RepositoryContract $store,
        string $key,
        Encrypter $encrypter,
        #[\SensitiveParameter] array $entry
    ): void {
        try {
            $payload = json_encode(['key' => $key] + $entry, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $store->put($key, $encrypter->encryptString($payload), $entry['expires_at'] - Carbon::now()->getTimestamp());
        } catch (\Throwable $e) {
            error_log("[laravel-secrets-manager] Could not cache [{$key}]: {$e->getMessage()}");
        }
    }

    protected function encrypter(): ?Encrypter
    {
        $key = (string) config('app.key');
        $cipher = config('app.cipher') ?? 'AES-256-CBC';

        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7));
        }

        if (! Encrypter::supported($key, $cipher)) {
            return null;
        }

        return new Encrypter(
            hash_hkdf('sha256', $key, strlen($key), 'paeire/laravel-secrets-manager cache'),
            $cipher
        );
    }

    protected function directory(): string
    {
        return $this->app->storagePath('framework/cache/secrets');
    }

    protected function store(array $config): RepositoryContract
    {
        $name = $config['store'] ?? null;

        if ($name === null || $name === '') {
            return new Repository(new SecretsFileStore(new Filesystem(), $this->directory()));
        }

        return $this->isolatedApp()->make('cache')->store($name);
    }

    protected function isolatedApp(): Application
    {
        if ($this->app->isBooted()) {
            return $this->app;
        }

        $app = clone $this->app;

        foreach (['cache', 'cache.store', 'db', 'redis'] as $service) {
            $app->forgetInstance($service);
        }

        $app->register(CacheServiceProvider::class, true);

        if (class_exists(RedisServiceProvider::class)) {
            $app->register(RedisServiceProvider::class, true);
        }

        return $app;
    }
}
