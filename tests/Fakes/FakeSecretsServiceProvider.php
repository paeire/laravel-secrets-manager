<?php

namespace Paeire\LaravelSecretsManager\Tests\Fakes;

use Paeire\LaravelSecretsManager\Secret;
use Paeire\LaravelSecretsManager\SecretSource;
use Paeire\LaravelSecretsManager\SecretsServiceProvider;

class FakeSecretsServiceProvider extends SecretsServiceProvider implements SecretSource
{
    public static array $secrets = [];

    public static int $fetchCount = 0;

    public static function reset(): void
    {
        static::$secrets = [];
        static::$fetchCount = 0;
    }

    public function register(): void
    {
        $this->app->instance(SecretSource::class, $this);

        parent::register();
    }

    public function get(string $secretId): Secret
    {
        static::$fetchCount++;

        $payload = static::$secrets[$secretId]
            ?? throw new \RuntimeException("No fake secret registered for [{$secretId}].");

        if ($payload instanceof \Throwable) {
            throw $payload;
        }

        return new Secret($payload, 'v1');
    }
}
