<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Aws\MockHandler;
use Aws\Result;
use Aws\SecretsManager\SecretsManagerClient;
use Paeire\LaravelSecretsManager\SecretsServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

class InvalidSecretTest extends TestCase
{
    public static function invalidSecrets(): array
    {
        return [
            'broken json' => [['SecretString' => '{"password": "sekret"']],
            'plain text' => [['SecretString' => 'sekret']],
            'scalar' => [['SecretString' => '"sekret"']],
            'empty' => [['SecretString' => '{}']],
            'binary' => [['SecretBinary' => 'sekret']],
        ];
    }

    #[DataProvider('invalidSecrets')]
    public function test_invalid_secret_fails_without_leaking_it(array $result): void
    {
        $this->bindResult($result);

        try {
            (new SecretsServiceProvider($this->app))->register();
        } catch (\UnexpectedValueException $e) {
            $this->assertStringNotContainsString('sekret', $e->getMessage());

            return;
        }

        $this->fail();
    }

    public function test_valid_secret_is_loaded(): void
    {
        $this->bindResult(['SecretString' => '{"services.demo.key": "ok"}']);

        (new SecretsServiceProvider($this->app))->register();

        $this->assertSame('ok', config('services.demo.key'));
    }

    private function bindResult(array $result): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.throw_on_failure', true);

        $this->app->instance(SecretsManagerClient::class, new SecretsManagerClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'x', 'secret' => 'x'],
            'handler' => new MockHandler([new Result($result)]),
        ]));
    }
}
