<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Paeire\LaravelSecretsManager\SecretsCache;

class RefreshSecretsCommandTest extends TestCase
{
    public function test_refresh_general_clears_general_cache_only(): void
    {
        config()->set('secrets.secret_id', 'app-secret');
        config()->set('secrets.cache', ['enabled' => true, 'store' => 'array', 'ttl' => 300]);

        $cache = $this->app->make(SecretsCache::class);
        $calls = 0;
        $fetch = function () use (&$calls) {
            $calls++;

            return ['k' => 'v'];
        };

        $key = SecretsCache::fullKey('app-secret');
        $cache->remember($key, config('secrets.cache'), $fetch);
        $cache->remember($key, config('secrets.cache'), $fetch);
        $this->assertSame(1, $calls); // second read served from cache

        $this->artisan('secrets:refresh --general')->assertExitCode(0);

        $cache->remember($key, config('secrets.cache'), $fetch);
        $this->assertSame(2, $calls); // re-fetched after the cache was cleared
    }

    public function test_refresh_without_flags_reports_both(): void
    {
        config()->set('secrets.secret_id', 'app-secret');
        config()->set('secrets.rds_secret_id', 'rds-secret');
        config()->set('secrets.cache', ['enabled' => true, 'store' => 'array', 'ttl' => 300]);
        config()->set('secrets.rds_cache', ['enabled' => true, 'store' => 'array', 'ttl' => 60]);

        $this->artisan('secrets:refresh')
            ->expectsOutputToContain('general secrets cache')
            ->expectsOutputToContain('RDS secrets cache')
            ->assertExitCode(0);
    }

    public function test_refresh_fails_when_an_enabled_cache_cannot_be_cleared(): void
    {
        config()->set('secrets.cache', ['enabled' => true, 'store' => 'missing', 'ttl' => 300]);
        config()->set('secrets.rds_cache', ['enabled' => true, 'store' => 'array', 'ttl' => 60]);
        config()->set('secrets.secret_id', 'app-secret');
        config()->set('secrets.rds_secret_id', 'rds-secret');

        $this->artisan('secrets:refresh')
            ->expectsOutputToContain('Could not clear the general')
            ->assertExitCode(1);
    }

    public function test_refresh_succeeds_when_the_broken_cache_is_disabled(): void
    {
        config()->set('secrets.cache', ['enabled' => false, 'store' => 'missing', 'ttl' => 300]);
        config()->set('secrets.secret_id', 'app-secret');

        $this->artisan('secrets:refresh --general')->assertExitCode(0);
    }
}
