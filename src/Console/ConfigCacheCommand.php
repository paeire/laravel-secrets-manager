<?php

namespace Paeire\LaravelSecretsManager\Console;

use Illuminate\Foundation\Console\ConfigCacheCommand as BaseConfigCacheCommand;
use Paeire\LaravelSecretsManager\SecretsServiceProvider;

class ConfigCacheCommand extends BaseConfigCacheCommand
{
    protected function getFreshConfiguration()
    {
        return SecretsServiceProvider::withoutSecrets(fn () => parent::getFreshConfiguration());
    }
}
