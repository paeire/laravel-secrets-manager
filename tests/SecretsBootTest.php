<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Aws\SecretsManager\SecretsManagerClient;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;
use Paeire\LaravelSecretsManager\SecretsServiceProvider;
use Paeire\LaravelSecretsManager\Tests\Fakes\AwsMock;

class SecretsBootTest extends Orchestra
{
    private static AwsMock $aws;

    private static array $overrides = [];

    private string $database;

    protected function setUp(): void
    {
        self::$aws = new AwsMock([
            'app-secret' => ['services.stripe.key' => 'sekret', 'database.connections.main.prefix' => 'from_secret_'],
        ]);
        self::$overrides = [];
        $this->database = (string) tempnam(sys_get_temp_dir(), 'secrets');

        parent::setUp();

        $this->clean();
        self::$aws->requested = [];
    }

    protected function tearDown(): void
    {
        $this->clean();
        @unlink($this->database);

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [SecretsServiceProvider::class];
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app->instance(SecretsManagerClient::class, self::$aws->client());
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'database.default' => 'main',
            'database.connections.main' => ['driver' => 'sqlite', 'database' => $this->database, 'prefix' => ''],
            'cache.default' => 'database',
            'cache.stores.database' => ['driver' => 'database', 'connection' => 'main', 'table' => 'cache'],
            'secrets.full_config' => true,
            'secrets.secret_id' => 'app-secret',
            'secrets.cache' => ['enabled' => true],
            ...self::$overrides,
        ]);
    }

    public function test_second_boot_reads_the_encrypted_file(): void
    {
        $this->boot();
        $this->boot();

        $this->assertSame(['app-secret'], self::$aws->requested);
        $this->assertSame('sekret', config('services.stripe.key'));

        $files = (new Filesystem())->allFiles(storage_path('framework/cache/secrets'));

        $this->assertCount(1, $files);
        $this->assertStringNotContainsString('sekret', $files[0]->getContents());
    }

    public function test_last_copy_is_used_when_aws_is_down(): void
    {
        self::$overrides = ['secrets.cache' => ['enabled' => true, 'ttl' => 0], 'secrets.throw_on_failure' => true];

        $this->boot();
        self::$aws->secrets['app-secret'] = AwsMock::timeout();
        $this->boot();

        $this->assertSame(['app-secret', 'app-secret'], self::$aws->requested);
        $this->assertSame('sekret', config('services.stripe.key'));
    }

    public function test_refresh_clears_the_file_used_at_boot(): void
    {
        $this->boot();
        $this->artisan('secrets:refresh')->assertExitCode(0);
        $this->boot();

        $this->assertSame(['app-secret', 'app-secret'], self::$aws->requested);
    }

    public function test_refresh_also_deletes_copies_of_secrets_no_longer_configured(): void
    {
        $this->boot();
        config()->set('secrets.secret_id', 'renamed');

        $this->artisan('secrets:refresh')->assertExitCode(0);

        $this->assertDirectoryDoesNotExist(storage_path('framework/cache/secrets'));
    }

    public function test_database_store_does_not_keep_a_connection_opened_before_the_secrets(): void
    {
        DB::connection('main')->statement(
            'create table cache (key varchar primary key, value text, expiration integer)'
        );
        self::$overrides = ['secrets.cache' => ['enabled' => true, 'store' => 'database']];

        $this->boot();
        $this->boot();

        $this->assertSame(['app-secret'], self::$aws->requested);
        $this->assertSame('from_secret_', DB::connection('main')->getTablePrefix());
    }

    private function boot(): void
    {
        $this->refreshApplication();
    }

    private function clean(): void
    {
        (new Filesystem())->deleteDirectory(storage_path('framework/cache/secrets'));
    }
}
