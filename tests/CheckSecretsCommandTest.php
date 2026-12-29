<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Paeire\LaravelSecretsManager\Console\CheckSecretsCommand;
use Paeire\LaravelSecretsManager\Tests\Fakes\FakeSecretsServiceProvider;

class CheckSecretsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app[Kernel::class]->registerCommand(new CheckSecretsCommand());
        FakeSecretsServiceProvider::$secrets = [
            'app' => ['services.stripe.key' => 'sekret', 'FLAT_KEY' => 'sekret'],
            'db' => ['username' => 'sekret', 'password' => 'sekret', 'engine' => 'sekret'],
        ];
        $this->registerSecrets();
        config()->set([
            'secrets.full_config' => true,
            'secrets.secret_id' => 'app',
            'secrets.rds_rotation' => true,
            'secrets.rds_secrets' => 'pgsql=db',
        ]);
    }

    public function test_it_shows_versions_and_targets_without_values(): void
    {
        $this->assertSame(0, Artisan::call('secrets:check'));

        $output = Artisan::output();

        $this->assertStringContainsString('app (version v1)', $output);
        $this->assertStringContainsString('services.stripe.key (config)', $output);
        $this->assertStringContainsString('FLAT_KEY (config and env)', $output);
        $this->assertStringContainsString('database.connections.pgsql.password', $output);
        $this->assertStringNotContainsString('engine', $output);
        $this->assertStringNotContainsString('sekret', $output);
    }

    public function test_it_fails_and_still_checks_the_rest_when_one_is_missing(): void
    {
        config()->set('secrets.secret_id', 'missing');

        $this->assertSame(1, Artisan::call('secrets:check'));

        $output = Artisan::output();

        $this->assertStringContainsString('missing: No fake secret', $output);
        $this->assertStringContainsString('db (version v1)', $output);
    }

    public function test_it_fails_when_a_database_secret_has_no_known_keys(): void
    {
        FakeSecretsServiceProvider::$secrets['db'] = ['DB_PASSWORD' => 'sekret'];

        $this->assertSame(1, Artisan::call('secrets:check'));
    }

    public function test_it_reports_the_problem_even_when_failures_stop_the_boot(): void
    {
        config()->set(['secrets.throw_on_failure' => true, 'secrets.secret_id' => 'missing']);
        $argv = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', 'secrets:check'];

        try {
            $this->registerSecrets();
        } finally {
            $_SERVER['argv'] = $argv;
        }

        $this->assertSame(1, Artisan::call('secrets:check'));
    }

    public function test_it_warns_when_nothing_is_enabled(): void
    {
        config()->set(['secrets.full_config' => false, 'secrets.rds_rotation' => false]);

        $this->artisan('secrets:check')->expectsOutputToContain('No secrets are enabled')->assertExitCode(0);
    }
}
