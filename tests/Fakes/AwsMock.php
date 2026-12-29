<?php

namespace Paeire\LaravelSecretsManager\Tests\Fakes;

use Aws\Command;
use Aws\CommandInterface;
use Aws\Result;
use Aws\SecretsManager\Exception\SecretsManagerException;
use Aws\SecretsManager\SecretsManagerClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;

final class AwsMock
{
    public array $requested = [];

    public function __construct(public array $secrets = [])
    {
    }

    public function client(): SecretsManagerClient
    {
        return new SecretsManagerClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'x', 'secret' => 'x'],
            'retries' => 0,
            'handler' => function (CommandInterface $command): PromiseInterface {
                $this->requested[] = $command['SecretId'];
                $secret = $this->secrets[$command['SecretId']] ?? self::error('ResourceNotFoundException', 400);

                return $secret instanceof \Throwable
                    ? Create::rejectionFor($secret)
                    : Create::promiseFor(new Result([
                        'SecretString' => json_encode($secret),
                        'VersionId' => 'version-1',
                    ]));
            },
        ]);
    }

    public static function timeout(): SecretsManagerException
    {
        return new SecretsManagerException('timed out', new Command('GetSecretValue'), ['connection_error' => true]);
    }

    public static function error(string $code, int $status): SecretsManagerException
    {
        return new SecretsManagerException($code, new Command('GetSecretValue'), [
            'code' => $code,
            'response' => new Response($status),
        ]);
    }
}
