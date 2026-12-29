<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Container\Container;

final class Secrets
{
    public static function fake(#[\SensitiveParameter] array $secrets = []): FakeSecretSource
    {
        $app = Container::getInstance();
        $source = new FakeSecretSource($secrets);

        ExportedEnv::beginFake();
        $app->instance(SecretSource::class, $source);
        $app->instance(ParameterStoreSource::class, $source);
        $app->make(SecretsLoader::class)->load();

        return $source;
    }
}
