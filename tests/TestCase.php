<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Orchestra\Testbench\TestCase as Orchestra;
use Paeire\LaravelSecretsManager\Console\RefreshSecretsCommand;
use Paeire\LaravelSecretsManager\SecretsCache;
use Paeire\LaravelSecretsManager\Tests\Fakes\FakeSecretsServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * The provider is registered manually per test (via registerSecrets) so
     * each test controls config and fake secrets before registration runs —
     * mirroring the real register() lifecycle without timing surprises.
     */
    protected function getPackageProviders($app): array
    {
        return [];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        FakeSecretsServiceProvider::reset();

        // Bind the cache helper and register the command so tests can resolve
        // both without the full boot cycle.
        $this->app->singleton(SecretsCache::class);
        $this->app[ConsoleKernel::class]->registerCommand(new RefreshSecretsCommand());
    }

    /**
     * Run the (faked) provider's register() against the current app.
     */
    protected function registerSecrets(): void
    {
        (new FakeSecretsServiceProvider($this->app))->register();
    }
}
