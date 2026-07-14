<?php

namespace Paeire\LaravelSecretsManager\Console;

use Illuminate\Console\Command;
use Paeire\LaravelSecretsManager\SecretsCache;

/**
 * Clears the cached secrets so they are re-fetched from AWS Secrets Manager on
 * the next boot/request. This command runs in its own process, so it does not
 * hot-reload the running config — it only invalidates the cache.
 */
class RefreshSecretsCommand extends Command
{
    protected $signature = 'secrets:refresh
                            {--general : Clear only the general (full_config) secrets cache}
                            {--rds : Clear only the RDS rotation secrets cache}';

    protected $description = 'Clear the secrets cache to force a reload from AWS Secrets Manager';

    public function handle(SecretsCache $cache): int
    {
        $onlyGeneral = (bool) $this->option('general');
        $onlyRds = (bool) $this->option('rds');
        $both = ! $onlyGeneral && ! $onlyRds; // no flags: clear both

        if ($both || $onlyGeneral) {
            $cache->forget(
                SecretsCache::fullKey(config('secrets.secret_id')),
                config('secrets.cache', [])
            );
            $this->info('Cleared general secrets cache.');
        }

        if ($both || $onlyRds) {
            $cache->forget(
                SecretsCache::rdsKey(config('secrets.rds_secret_id')),
                config('secrets.rds_cache', [])
            );
            $this->info('Cleared RDS secrets cache.');
        }

        $this->line('Secrets will be reloaded from AWS on the next boot.');

        return self::SUCCESS;
    }
}
