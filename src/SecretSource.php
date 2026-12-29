<?php

namespace Paeire\LaravelSecretsManager;

interface SecretSource
{
    public function get(string $secretId): Secret;
}
