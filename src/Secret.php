<?php

namespace Paeire\LaravelSecretsManager;

final class Secret
{
    public function __construct(
        #[\SensitiveParameter] public readonly array $values,
        public readonly ?string $version = null,
        public readonly array $versions = [],
    ) {
    }

    public function __debugInfo(): array
    {
        return ['keys' => array_keys($this->values), 'version' => $this->version];
    }
}
