<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Paeire\LaravelSecretsManager\Tests\Fakes\FakeSecretsServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

class EnvExportTest extends TestCase
{
    public function test_config_paths_are_not_exported_to_the_environment(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => ['services.stripe.key' => 'sk_test_123'],
        ];

        $this->registerSecrets();

        $this->assertSame('sk_test_123', config('services.stripe.key'));
        $this->assertFalse(getenv('services.stripe.key'));
        $this->assertArrayNotHasKey('services.stripe.key', $_ENV);
        $this->assertArrayNotHasKey('services.stripe.key', $_SERVER);
    }

    #[DataProvider('childProcesses')]
    public function test_a_child_process_gets_back_the_original_environment(string $load, ?string $original): void
    {
        $name = 'INHERITED_SECRET_'.md5($this->dataName());
        config()->set(['secrets.full_config' => true, 'secrets.secret_id' => 'app-secret']);
        FakeSecretsServiceProvider::$secrets = ['app-secret' => [$name => 'sekret']];
        $_SERVER[$name] = $_ENV[$name] = $original;
        putenv($original === null ? $name : "{$name}={$original}");

        $this->registerSecrets();

        $script = <<<'PHP'
            require $argv[1];
            $provider = Paeire\LaravelSecretsManager\SecretsServiceProvider::class;
            if ($argv[2] === 'secrets first') {
                (new ReflectionMethod($provider, 'exportEnv'))
                    ->invoke((new ReflectionClass($provider))->newInstanceWithoutConstructor(), $argv[3], 'sekret');
            }
            $read = fn () => [getenv($argv[3]), $_ENV[$argv[3]] ?? null, $_SERVER[$argv[3]] ?? null];
            echo json_encode([$provider::withoutSecrets($read), getenv($argv[3])]);
            PHP;
        $child = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__).'/vendor/autoload.php', $load, $name]);

        $this->assertSame(
            [[$original ?? false, $original, $original], 'sekret'],
            json_decode($child->mustRun()->getOutput(), true)
        );
    }

    public static function childProcesses(): array
    {
        return [
            'config:cache first' => ['', null],
            'secrets first' => ['secrets first', null],
            'real variable with the same name' => ['', 'real'],
            'real variable, secrets first' => ['secrets first', 'real'],
        ];
    }
}
