<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Aws\Exception\CredentialsException;
use Aws\SecretsManager\SecretsManagerClient;
use Paeire\LaravelSecretsManager\AwsSecretSource;
use Paeire\LaravelSecretsManager\Tests\Fakes\AwsMock;
use PHPUnit\Framework\Attributes\DataProvider;

class AwsSecretSourceTest extends TestCase
{
    public function test_a_server_that_never_answers_is_abandoned(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        config()->set('secrets', ['region' => 'us-east-1', 'timeout' => '0.2', 'connect_timeout' => '0.2', 'retries' => '1']);

        $this->withEnv([
            'AWS_ENDPOINT_URL' => 'http://'.stream_socket_get_name($server, false),
            'AWS_ACCESS_KEY_ID' => 'x',
            'AWS_SECRET_ACCESS_KEY' => 'x',
        ], function () use ($server) {
            $start = microtime(true);

            try {
                (new AwsSecretSource($this->app))->get('app-secret');
                $this->fail();
            } catch (\Aws\Exception\AwsException $e) {
                $this->assertTrue(AwsSecretSource::isOutage($e));
            }

            $this->assertLessThan(3, microtime(true) - $start);

            $attempts = 0;

            while (@stream_socket_accept($server, 0)) {
                $attempts++;
            }

            $this->assertSame(2, $attempts);
        });
    }

    public function test_limits_that_are_not_numbers_use_the_defaults(): void
    {
        config()->set('secrets', ['timeout' => 'abc', 'connect_timeout' => '-1', 'retries' => '']);
        $source = new class ($this->app) extends AwsSecretSource {
            public function options(): array
            {
                return $this->clientOptions();
            }
        };

        $this->assertSame(['connect_timeout' => 2.0, 'timeout' => 5.0], $source->options()['http']);
        $this->assertSame(2, $source->options()['retries']);
    }

    public function test_it_returns_the_version(): void
    {
        $this->app->instance(SecretsManagerClient::class, (new AwsMock(['app' => ['a' => 'sekret']]))->client());

        $secret = (new AwsSecretSource($this->app))->get('app');

        $this->assertSame(['a' => 'sekret'], $secret->values);
        $this->assertSame('version-1', $secret->version);
        $this->assertStringNotContainsString('sekret', print_r($secret, true));
    }

    public static function failures(): array
    {
        return [
            'timeout' => [AwsMock::timeout(), true],
            'no credentials' => [new CredentialsException('x'), true],
            'server error' => [AwsMock::error('InternalServiceError', 500), true],
            'throttling' => [AwsMock::error('ThrottlingException', 400), true],
            'access denied' => [AwsMock::error('AccessDeniedException', 400), false],
            'deleted' => [AwsMock::error('ResourceNotFoundException', 400), false],
            'invalid json' => [new \UnexpectedValueException('x'), false],
        ];
    }

    #[DataProvider('failures')]
    public function test_only_service_problems_count_as_an_outage(\Throwable $e, bool $expected): void
    {
        $this->assertSame($expected, AwsSecretSource::isOutage($e));
    }

    private function withEnv(array $values, callable $callback): void
    {
        $previous = array_map(fn ($key) => getenv($key), array_combine(array_keys($values), array_keys($values)));

        foreach ($values as $key => $value) {
            putenv("{$key}={$value}");
        }

        try {
            $callback();
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : "{$key}={$value}");
            }
        }
    }
}
