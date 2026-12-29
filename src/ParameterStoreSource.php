<?php

namespace Paeire\LaravelSecretsManager;

use Aws\Ssm\SsmClient;
use Illuminate\Contracts\Foundation\Application;

class ParameterStoreSource implements SecretSource
{
    use ConfiguresAwsClients;

    public function __construct(protected Application $app)
    {
    }

    public function get(string $secretId): Secret
    {
        $client = $this->client();
        $values = [];
        $versions = [];
        $token = null;

        do {
            $result = $client->getParametersByPath(array_filter([
                'Path' => $secretId,
                'Recursive' => true,
                'WithDecryption' => true,
                'NextToken' => $token,
            ]));

            foreach ($result['Parameters'] ?? [] as $parameter) {
                $key = $this->key($secretId, $parameter['Name']);
                $values[$key] = $this->value($parameter);
                $versions[$key] = (string) ($parameter['Version'] ?? 'unknown');
            }

            $token = $result['NextToken'] ?? null;
        } while ($token);

        if ($values === []) {
            throw new \UnexpectedValueException("Parameter Store path [{$secretId}] has no parameters.");
        }

        return new Secret($values, null, $versions);
    }

    protected function key(string $path, string $name): string
    {
        $prefix = rtrim($path, '/').'/';
        $name = str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : ltrim($name, '/');

        return str_replace('/', '.', $name);
    }

    protected function value(#[\SensitiveParameter] array $parameter): mixed
    {
        $value = $parameter['Value'];

        if (($parameter['Type'] ?? null) === 'StringList') {
            return explode(',', $value);
        }

        return match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => $value,
        };
    }

    protected function client(): SsmClient
    {
        return $this->app->bound(SsmClient::class)
            ? $this->app->make(SsmClient::class)
            : new SsmClient($this->clientOptions());
    }
}
