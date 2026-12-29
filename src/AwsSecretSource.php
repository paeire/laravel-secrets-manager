<?php

namespace Paeire\LaravelSecretsManager;

use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Aws\SecretsManager\SecretsManagerClient;
use Illuminate\Contracts\Foundation\Application;

class AwsSecretSource implements SecretSource
{
    use ConfiguresAwsClients;

    private const THROTTLING_CODES = [
        'RequestLimitExceeded',
        'RequestThrottled',
        'RequestThrottledException',
        'ThrottledException',
        'Throttling',
        'ThrottlingException',
        'TooManyRequestsException',
    ];

    public function __construct(protected Application $app)
    {
    }

    public static function isOutage(\Throwable $e): bool
    {
        if ($e instanceof CredentialsException) {
            return true;
        }

        return $e instanceof AwsException && (
            $e->isConnectionError()
            || ($e->getStatusCode() ?? 500) >= 500
            || $e->getStatusCode() === 429
            || in_array($e->getAwsErrorCode(), self::THROTTLING_CODES, true)
        );
    }

    public function get(string $secretId): Secret
    {
        $result = $this->client()->getSecretValue(['SecretId' => $secretId]);
        $values = json_decode($result['SecretString'] ?? '', true);

        if (! is_array($values) || $values === []) {
            throw new \UnexpectedValueException("Secret [{$secretId}] is not a non-empty JSON object.");
        }

        return new Secret($values, $result['VersionId'] ?? null);
    }

    protected function client(): SecretsManagerClient
    {
        if ($this->app->bound(SecretsManagerClient::class)) {
            return $this->app->make(SecretsManagerClient::class);
        }

        return new SecretsManagerClient($this->clientOptions());
    }
}
