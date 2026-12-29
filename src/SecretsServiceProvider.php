<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Foundation\Console\ConfigCacheCommand as BaseConfigCacheCommand;
use Illuminate\Support\ServiceProvider;
use Paeire\LaravelSecretsManager\Console\CheckSecretsCommand;
use Paeire\LaravelSecretsManager\Console\ConfigCacheCommand;
use Paeire\LaravelSecretsManager\Console\RefreshSecretsCommand;

class SecretsServiceProvider extends ServiceProvider
{
    private const MAINTENANCE_COMMANDS = [
        'cache:clear',
        'config:clear',
        'down',
        'optimize:clear',
        'package:discover',
        'secrets:check',
        'secrets:refresh',
        'up',
        'vendor:publish',
    ];

    private static bool $skipSecrets = false;

    public static function withoutSecrets(callable $callback): mixed
    {
        $previous = self::$skipSecrets;
        self::$skipSecrets = true;

        try {
            return ExportedEnv::without($callback);
        } finally {
            self::$skipSecrets = $previous;
        }
    }

    public function register(): void
    {
        if (! self::$skipSecrets) {
            ExportedEnv::endFake();
        }

        // Merge defaults FIRST so config('secrets.*') always resolves, whether
        // or not the host app has published config/secrets.php. Reading these
        // flags before merging is what caused secrets to silently not load.
        $this->mergeConfigFrom(__DIR__ . '/../config/secrets.php', 'secrets');

        $this->app->singletonIf(SecretsCache::class);
        $this->app->singletonIf(SecretsLoader::class);
        $this->app->bindIf(SecretSource::class, AwsSecretSource::class);

        $this->app->extend(
            BaseConfigCacheCommand::class,
            fn ($command, $app) => new ConfigCacheCommand($app['files'])
        );

        if (self::$skipSecrets || $this->isRunning('config:cache', 'optimize')) {
            return;
        }

        $this->app->make(SecretsLoader::class)->load(neverThrow: $this->isMaintenanceCommand());
    }

    protected function mergeConfigFrom($path, $key): void
    {
        parent::mergeConfigFrom($path, $key);

        if ($this->app->configurationIsCached()) {
            return;
        }

        $defaults = require $path;

        foreach (['cache', 'rds_cache'] as $section) {
            config()->set("{$key}.{$section}", array_merge(
                $defaults[$section],
                (array) config("{$key}.{$section}", [])
            ));
        }
    }

    protected function isMaintenanceCommand(): bool
    {
        if (! $this->app->runningInConsole()) {
            return false;
        }

        return in_array($this->commandName(), self::MAINTENANCE_COMMANDS, true);
    }

    protected function isRunning(string ...$commands): bool
    {
        return $this->app->runningInConsole()
            && in_array($this->commandName(), $commands, true);
    }

    private function commandName(): ?string
    {
        foreach (array_slice($_SERVER['argv'] ?? [], 1) as $argument) {
            if (! str_starts_with($argument, '-')) {
                return $argument;
            }
        }

        return null;
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/secrets.php' => config_path('secrets.php'),
        ], ['config', 'secrets-config']);

        if ($this->app->runningInConsole()) {
            $this->commands([CheckSecretsCommand::class, RefreshSecretsCommand::class]);
        }
    }
}
