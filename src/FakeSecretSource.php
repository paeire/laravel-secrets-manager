<?php

namespace Paeire\LaravelSecretsManager;

class FakeSecretSource implements SecretSource
{
    private array $requested = [];

    public function __construct(#[\SensitiveParameter] private array $secrets = [])
    {
    }

    public function get(string $secretId): Secret
    {
        $this->requested[] = $secretId;

        $secret = $this->secrets[$secretId]
            ?? throw new \OutOfBoundsException("No fake secret registered for [{$secretId}].");

        if ($secret instanceof \Throwable) {
            throw $secret;
        }

        return new Secret($secret, 'fake', array_fill_keys(array_keys($secret), 'fake'));
    }

    public function requested(): array
    {
        return $this->requested;
    }
}
