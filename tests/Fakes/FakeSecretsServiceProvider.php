<?php

namespace Paeire\LaravelSecretsManager\Tests\Fakes;

use Paeire\LaravelSecretsManager\SecretsServiceProvider;

/**
 * Test double that replaces the AWS call in {@see SecretsServiceProvider} with
 * in-memory data, and counts how many times a secret is actually fetched so
 * caching behaviour can be asserted. No network is used.
 */
class FakeSecretsServiceProvider extends SecretsServiceProvider
{
    /**
     * Map of secretId => array payload, or a Throwable to simulate a failure.
     *
     * @var array<string, array<string, mixed>|\Throwable>
     */
    public static array $secrets = [];

    public static int $fetchCount = 0;

    public static function reset(): void
    {
        static::$secrets = [];
        static::$fetchCount = 0;
    }

    protected function fetchSecret(string $secretId): array
    {
        static::$fetchCount++;

        if (! array_key_exists($secretId, static::$secrets)) {
            throw new \RuntimeException("No fake secret registered for [{$secretId}].");
        }

        $payload = static::$secrets[$secretId];

        if ($payload instanceof \Throwable) {
            throw $payload;
        }

        return $payload;
    }
}
