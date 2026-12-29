<?php

namespace Paeire\LaravelSecretsManager;

trait ConfiguresAwsClients
{
    protected function clientOptions(): array
    {
        return [
            'region' => config('secrets.region', 'us-east-1'),
            'version' => 'latest',
            'retries' => (int) $this->limit('retries', 2),
            'http' => [
                'connect_timeout' => $this->limit('connect_timeout', 2),
                'timeout' => $this->limit('timeout', 5),
            ],
        ];
    }

    private function limit(string $name, float $default): float
    {
        $value = config("secrets.{$name}", $default);

        return is_numeric($value) && $value >= 0 ? (float) $value : $default;
    }
}
