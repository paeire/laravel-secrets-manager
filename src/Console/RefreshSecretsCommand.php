<?php

namespace Paeire\LaravelSecretsManager\Console;

use Illuminate\Console\Command;
use Paeire\LaravelSecretsManager\SecretsCache;
use Paeire\LaravelSecretsManager\SecretsLoader;

/**
 * Clears the cached secrets so they are re-fetched from AWS Secrets Manager on
 * the next boot/request. This command runs in its own process, so it does not
 * hot-reload the running config — it only invalidates the cache.
 */
class RefreshSecretsCommand extends Command
{
    protected $signature = 'secrets:refresh
                            {--general : Clear only the general (full_config) secrets cache}
                            {--parameters : Clear only the Parameter Store cache}
                            {--rds : Clear only the RDS rotation secrets cache}';

    protected $description = 'Clear the secrets cache to force a reload from AWS Secrets Manager';

    public function handle(SecretsCache $cache, SecretsLoader $loader): int
    {
        $onlyGeneral = (bool) $this->option('general');
        $onlyParameters = (bool) $this->option('parameters');
        $onlyRds = (bool) $this->option('rds');
        $cleared = true;
        $all = ! $onlyGeneral && ! $onlyParameters && ! $onlyRds;

        if ($all || $onlyGeneral) {
            $cleared = $this->clear('general', config('secrets.cache', []), $cache, fn () => array_map(
                [SecretsCache::class, 'fullKey'],
                $loader->generalSecretIds()
            ));
        }

        if ($onlyParameters || ($all && config('secrets.parameter_store'))) {
            $cleared = $this->clear('Parameter Store', config('secrets.cache', []), $cache, fn () => array_map(
                [SecretsCache::class, 'parametersKey'],
                $loader->parameterPaths()
            )) && $cleared;
        }

        if ($all || $onlyRds) {
            $cleared = $this->clear('RDS', config('secrets.rds_cache', []), $cache, fn () => array_map(
                [SecretsCache::class, 'rdsKey'],
                array_values($loader->databaseSecretIds())
            )) && $cleared;
        }

        if ($all && ! $cache->forgetFiles()) {
            $cleared = $this->report('stored', false);
        }

        if (! $cleared) {
            return self::FAILURE;
        }

        $this->line('Secrets will be reloaded from AWS on the next boot.');

        return self::SUCCESS;
    }

    protected function clear(string $name, array $config, SecretsCache $cache, callable $keys): bool
    {
        $cleared = true;

        try {
            foreach ($keys() as $key) {
                $cleared = $cache->forget($key, $config) && $cleared;
            }
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            $cleared = empty($config['enabled']);
        }

        return $this->report($name, $cleared);
    }

    protected function report(string $name, bool $cleared): bool
    {
        if ($cleared) {
            $this->info("Cleared {$name} secrets cache.");
        } else {
            $this->error("Could not clear the {$name} secrets cache. Old values may still be in use.");
        }

        return $cleared;
    }
}
