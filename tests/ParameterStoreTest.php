<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Aws\CommandInterface;
use Aws\Result;
use Aws\SecretsManager\SecretsManagerClient;
use Aws\Ssm\SsmClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Paeire\LaravelSecretsManager\Console\CheckSecretsCommand;
use Paeire\LaravelSecretsManager\Secrets;
use Paeire\LaravelSecretsManager\SecretsServiceProvider;
use Paeire\LaravelSecretsManager\Tests\Fakes\AwsMock;
use PHPUnit\Framework\Attributes\DataProvider;

class ParameterStoreTest extends TestCase
{
    private array $requests = [];

    private array|\Throwable $pages = [];

    private ?string $configPath = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app[Kernel::class]->registerCommand(new CheckSecretsCommand());
        $this->app->instance(SsmClient::class, new SsmClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'x', 'secret' => 'x'],
            'retries' => 0,
            'handler' => function (CommandInterface $command): PromiseInterface {
                $this->requests[] = array_diff_key($command->toArray(), ['@http' => 1, '@context' => 1]);

                if ($this->pages instanceof \Throwable) {
                    return Create::rejectionFor($this->pages);
                }

                $page = (int) ($command['NextToken'] ?? 0);

                return Create::promiseFor(new Result(array_filter([
                    'Parameters' => $this->pages[$command['Path']][$page] ?? [],
                    'NextToken' => isset($this->pages[$command['Path']][$page + 1]) ? (string) ($page + 1) : null,
                ])));
            },
        ]));
        config()->set(['secrets.parameter_store' => true, 'secrets.parameter_store_path' => 'app/prod/']);
    }

    protected function tearDown(): void
    {
        config()->set(['secrets.full_config' => false, 'secrets.parameter_store' => false]);
        Secrets::fake();
        (new SecretsServiceProvider($this->app))->register();

        if ($this->configPath !== null) {
            (new Filesystem())->deleteDirectory($this->configPath);
        }

        parent::tearDown();
    }

    public function test_every_page_is_loaded_and_names_become_config_paths(): void
    {
        $this->pages = ['/app/prod' => [
            [$this->parameter('/app/prod/services/stripe/key', 'sekret')],
            [],
            [$this->parameter('/app/prod/services.mailgun.secret', 'sekret2')],
        ]];

        $this->load();

        $this->assertSame('sekret', config('services.stripe.key'));
        $this->assertSame('sekret2', config('services.mailgun.secret'));
        $this->assertCount(3, $this->requests);
        $this->assertSame(['Path' => '/app/prod', 'Recursive' => true, 'WithDecryption' => true], $this->requests[0]);
        $this->assertSame('2', $this->requests[2]['NextToken']);
    }

    public function test_values_are_converted_like_env(): void
    {
        $this->pages = ['/app/prod' => [[
            $this->parameter('/app/prod/app/debug', 'false'),
            $this->parameter('/app/prod/demo/on', 'TRUE'),
            $this->parameter('/app/prod/demo/none', 'null'),
            $this->parameter('/app/prod/demo/port', '0123'),
            $this->parameter('/app/prod/demo/hosts', 'a,b', 'StringList'),
        ]]];
        config()->set('demo.none', 'before');

        $this->load();

        $this->assertFalse(config('app.debug'));
        $this->assertTrue(config('demo.on'));
        $this->assertNull(config('demo.none'));
        $this->assertSame('0123', config('demo.port'));
        $this->assertSame(['a', 'b'], config('demo.hosts'));
    }

    public function test_laravel_default_names_reach_the_config_files_that_read_them(): void
    {
        $this->useConfig('database', <<<'PHP'
            <?php return [
                'connections' => [
                    'mysql' => ['password' => env('DB_PASSWORD', ''), 'port' => (int) env('DB_PORT', 3306)],
                    'other' => ['password' => env('OTHER_PASSWORD', 'untouched')],
                    'url' => 'mysql://'.env('DB_USERNAME', 'root').'@localhost',
                ],
                'redis' => ['password' => env('REDIS_PASSWORD', 'x')],
                'debug' => (bool) env('DB_DEBUG', false),
                'object' => new stdClass(),
            ];
            PHP);
        config()->set([
            'database.connections.mysql.port' => 3307,
            'database.connections.other.password' => 'own',
            'database.debug' => true,
        ]);
        $this->pages = ['/app/prod' => [[
            $this->parameter('/app/prod/DB_PASSWORD', 'sekret'),
            $this->parameter('/app/prod/DB_PORT', '3306'),
            $this->parameter('/app/prod/DB_USERNAME', 'admin'),
            $this->parameter('/app/prod/DB_DEBUG', 'false'),
            $this->parameter('/app/prod/REDIS_PASSWORD', 'null'),
        ]]];

        $this->load();

        $this->assertSame('sekret', config('database.connections.mysql.password'));
        $this->assertSame(3306, config('database.connections.mysql.port'));
        $this->assertSame('own', config('database.connections.other.password'));
        $this->assertSame('mysql://admin@localhost', config('database.connections.url'));
        $this->assertFalse(config('database.debug'));
        $this->assertNull(config('database.redis.password'));
        $this->assertNull(env('DB_PASSWORD'));
        $this->assertFalse(getenv('DB_PASSWORD'));
        $this->assertSame('sekret', config('DB_PASSWORD'));

        Artisan::call('secrets:check');
        $output = Artisan::output();
        $this->assertStringContainsString('DB_PASSWORD (version 3)', $output);
        $this->assertStringContainsString('-> database.connections.mysql.password', $output);
        $this->assertStringNotContainsString('sekret', $output);
    }

    public function test_a_config_path_wins_over_a_name_read_by_the_same_place(): void
    {
        $this->useConfig('database', "<?php return ['password' => env('DB_PASSWORD')];");
        $this->pages = ['/app/prod' => [[
            $this->parameter('/app/prod/database/password', 'direct'),
            $this->parameter('/app/prod/DB_PASSWORD', 'by-name'),
        ]]];

        $this->load();

        $this->assertSame('direct', config('database.password'));
    }

    public static function unusableConfigFiles(): array
    {
        return [
            'throws' => ["<?php if (env('DB_PASSWORD')) { throw new RuntimeException(env('DB_PASSWORD')); } return [];"],
            'only accepts the parameter' => ["<?php if (env('DB_PASSWORD') !== 'sekret') { throw new RuntimeException('invalid'); } return ['x' => env('DB_PASSWORD')];"],
            'declares a function' => ["<?php function secrets_test_helper() {} return ['x' => env('DB_PASSWORD')];"],
            'declares a class' => ["<?php final class SecretsTestHelper {} return ['x' => env('DB_PASSWORD')];"],
        ];
    }

    #[DataProvider('unusableConfigFiles')]
    public function test_a_config_file_that_cannot_be_evaluated_stops_the_boot(string $contents): void
    {
        $this->useConfig('broken', $contents);
        $this->pages = ['/app/prod' => [[$this->parameter('/app/prod/DB_PASSWORD', 'sekret')]]];

        try {
            $this->load();
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString('[broken]', $e->getMessage());
            $this->assertStringNotContainsString('sekret', $e->getMessage());
            $this->assertNull(config('DB_PASSWORD'));

            return;
        }

        $this->fail();
    }

    public function test_a_config_file_that_only_accepts_some_values_gets_the_parameter(): void
    {
        $_SERVER['SECRETS_TEST_MODE'] = 'sandbox';
        $this->useConfig('strict', <<<'PHP'
            <?php
            if (! in_array(env('SECRETS_TEST_MODE'), ['sandbox', 'live'], true)) {
                throw new RuntimeException('invalid mode');
            }
            return ['mode' => env('SECRETS_TEST_MODE'), 'other' => 'from-file'];
            PHP);
        config()->set('strict', ['mode' => 'sandbox', 'other' => 'changed']);
        $this->pages = ['/app/prod' => [[$this->parameter('/app/prod/SECRETS_TEST_MODE', 'live')]]];

        try {
            $this->load();
        } finally {
            unset($_SERVER['SECRETS_TEST_MODE']);
        }

        $this->assertSame(['mode' => 'live', 'other' => 'changed'], config('strict'));
    }

    public function test_closures_and_class_constants_in_nested_files_are_allowed(): void
    {
        $this->useConfig('mail/extra', "<?php namespace App\\Config; use function strtoupper; return ['class' => \\stdClass::class, 'password' => (function () { return strtoupper((string) env('DB_PASSWORD')); })()];");
        $this->pages = ['/app/prod' => [[$this->parameter('/app/prod/DB_PASSWORD', 'sekret')]]];

        $this->load();

        $this->assertSame('SEKRET', config('mail.extra.password'));
    }

    public function test_anonymous_classes_and_guarded_functions_are_allowed(): void
    {
        $this->useConfig('one', "<?php \$x = new class { public function name() { return 'x'; } }; return ['password' => env('DB_PASSWORD')];");
        $this->useConfig('two', "<?php if (! function_exists('secrets_guarded')) { function secrets_guarded() {} } return ['password' => env('DB_PASSWORD')];");
        $this->pages = ['/app/prod' => [[$this->parameter('/app/prod/DB_PASSWORD', 'sekret')]]];

        $this->load();

        $this->assertSame('sekret', config('one.password'));
        $this->assertSame('sekret', config('two.password'));
    }

    public function test_only_maintenance_commands_run_without_parameters(): void
    {
        $this->pages = AwsMock::timeout();
        $argv = $_SERVER['argv'];

        try {
            foreach (['secrets:refresh', 'down', 'package:discover'] as $command) {
                $_SERVER['argv'] = ['artisan', '--ansi', $command];
                $this->load();
            }

            $_SERVER['argv'] = ['artisan', 'queue:work', 'down'];
            $this->expectExceptionMessage('timed out');
            $this->load();
        } finally {
            $_SERVER['argv'] = $argv;
        }
    }

    public function test_the_boot_stops_without_parameters_unless_they_are_optional(): void
    {
        $this->pages = AwsMock::error('ThrottlingException', 400);
        config()->set('secrets.parameter_store_required', false);
        $this->load();

        config()->set('secrets.parameter_store_required', true);
        $this->expectExceptionMessage('ThrottlingException');
        $this->load();
    }

    public function test_the_root_path_accepts_names_without_a_slash(): void
    {
        config()->set('secrets.parameter_store_path', '/');
        $this->pages = ['/' => [[$this->parameter('demo.one', '1'), $this->parameter('/demo/two', '2')]]];

        $this->load();

        $this->assertSame(['one' => '1', 'two' => '2'], config('demo'));
    }

    public function test_later_paths_win_and_secrets_with_the_same_id_are_not_mixed(): void
    {
        $secrets = new AwsMock(['/app' => ['demo.source' => 'secrets-manager', 'demo.kept' => 'yes']]);
        $this->app->instance(SecretsManagerClient::class, $secrets->client());
        config()->set([
            'secrets.full_config' => true,
            'secrets.secret_id' => '/app',
            'secrets.parameter_store_path' => '/app, /app/prod',
        ]);
        $this->pages = [
            '/app' => [[$this->parameter('/app/demo/source', 'app'), $this->parameter('/app/demo/shared', 'app')]],
            '/app/prod' => [[$this->parameter('/app/prod/demo/source', 'prod')]],
        ];

        $this->load();

        $this->assertSame(['source' => 'prod', 'kept' => 'yes', 'shared' => 'app'], config('demo'));
    }

    public function test_an_empty_path_is_a_failure(): void
    {
        config()->set('secrets.throw_on_failure', true);

        $this->expectExceptionMessage('Parameter Store path [/app/prod] has no parameters.');
        $this->load();
    }

    public function test_a_missing_path_setting_is_a_failure(): void
    {
        config()->set(['secrets.throw_on_failure' => true, 'secrets.parameter_store_path' => null]);

        $this->expectExceptionMessage('PARAMETER_STORE_PATH is empty.');
        $this->load();
    }

    public function test_parameters_use_the_cache_until_refreshed(): void
    {
        config()->set('secrets.cache', ['enabled' => true, 'store' => 'array', 'ttl' => 300]);
        $this->pages = ['/app/prod' => [[$this->parameter('/app/prod/demo/key', 'one')]]];

        $this->load();
        $this->pages = ['/app/prod' => [[$this->parameter('/app/prod/demo/key', 'two')]]];
        $this->load();
        $this->assertSame('one', config('demo.key'));

        $this->artisan('secrets:refresh --parameters')
            ->expectsOutputToContain('Cleared Parameter Store')
            ->assertExitCode(0);
        $this->load();
        $this->assertSame('two', config('demo.key'));
        $this->assertCount(2, $this->requests);
    }

    public function test_the_last_copy_is_used_when_parameter_store_is_down(): void
    {
        config()->set('secrets.cache', ['enabled' => true, 'store' => 'array', 'ttl' => 0]);
        $this->pages = ['/app/prod' => [[$this->parameter('/app/prod/demo/key', 'one')]]];

        $this->load();
        config()->set('demo.key', null);
        $this->pages = AwsMock::timeout();
        $this->load();

        $this->assertSame('one', config('demo.key'));
    }

    public function test_check_shows_versions_without_values(): void
    {
        $this->pages = ['/app/prod' => [[
            $this->parameter('/app/prod/services/stripe/key', 'sekret'),
            $this->parameter('/app/prod/FLAT_KEY', 'sekret'),
        ]]];
        $this->load();

        $this->assertSame(0, Artisan::call('secrets:check'));

        $output = Artisan::output();

        $this->assertStringContainsString('/app/prod', $output);
        $this->assertStringContainsString('services.stripe.key (version 3)', $output);
        $this->assertStringContainsString('FLAT_KEY (version 3)', $output);
        $this->assertStringContainsString("no config file reads it, use config('FLAT_KEY')", $output);
        $this->assertStringContainsString('SECRETS_CACHE is off', $output);
        $this->assertStringNotContainsString('sekret', $output);

        $this->pages = AwsMock::error('AccessDeniedException', 400);
        $this->assertSame(1, Artisan::call('secrets:check'));
    }

    public function test_fake_replaces_parameter_store(): void
    {
        config()->set('secrets.parameter_store_required', false);
        $this->load();
        $this->requests = [];

        $fake = Secrets::fake(['/app/prod' => ['services.stripe.key' => 'fake']]);

        $this->assertSame('fake', config('services.stripe.key'));
        $this->assertSame(['/app/prod'], $fake->requested());
        $this->assertSame([], $this->requests);
    }

    private function useConfig(string $name, string $contents): void
    {
        $this->configPath ??= sys_get_temp_dir().'/secrets-config-'.bin2hex(random_bytes(4));
        $file = "{$this->configPath}/{$name}.php";
        (new Filesystem())->ensureDirectoryExists(dirname($file));
        file_put_contents($file, $contents);
        $this->app->useConfigPath($this->configPath);
    }

    private function load(): void
    {
        (new SecretsServiceProvider($this->app))->register();
    }

    private function parameter(string $name, string $value, string $type = 'SecureString'): array
    {
        return ['Name' => $name, 'Value' => $value, 'Type' => $type, 'Version' => 3];
    }
}
