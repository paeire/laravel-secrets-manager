<?php

namespace Paeire\LaravelSecretsManager\Console;

use Illuminate\Console\Command;
use Paeire\LaravelSecretsManager\ConfigFiles;
use Paeire\LaravelSecretsManager\ExportedEnv;
use Paeire\LaravelSecretsManager\ParameterStoreSource;
use Paeire\LaravelSecretsManager\Secret;
use Paeire\LaravelSecretsManager\SecretsLoader;
use Paeire\LaravelSecretsManager\SecretSource;

class CheckSecretsCommand extends Command
{
    protected $signature = 'secrets:check';

    protected $description = 'Read every enabled secret from AWS and show where it goes, without showing values';

    public function handle(SecretsLoader $loader): int
    {
        $source = $this->laravel->make(SecretSource::class);
        $general = (bool) config('secrets.full_config');
        $parameters = (bool) config('secrets.parameter_store');
        $rds = (bool) config('secrets.rds_rotation');

        if (! $general && ! $parameters && ! $rds) {
            $this->warn('No secrets are enabled. Set FULL_CONFIG, PARAMETER_STORE or RDS_ROTATION to true.');

            return self::SUCCESS;
        }

        $passed = true;

        if ($general) {
            $passed = $this->attempt('General secrets', function () use ($loader, $source) {
                return $this->all($loader->generalSecretIds(), fn (string $secretId) => $this->check(
                    $secretId,
                    $source,
                    fn (Secret $secret) => $this->generalTargets($secret)
                ));
            });
        }

        if ($parameters) {
            if (! config('secrets.cache.enabled')) {
                $this->warn('SECRETS_CACHE is off, so every boot calls Parameter Store. Its default limit is 40 calls per second.');
            }

            $passed = $this->attempt('Parameter Store', function () use ($loader) {
                $source = $this->laravel->make(ParameterStoreSource::class);

                return $this->all($loader->parameterPaths(), fn (string $path) => $this->check(
                    $path,
                    $source,
                    fn (Secret $secret) => $this->parameterTargets($secret)
                ));
            }) && $passed;
        }

        if ($rds) {
            $passed = $this->attempt('Database secrets', function () use ($loader, $source) {
                $secrets = $loader->databaseSecretIds();

                return $this->all(array_keys($secrets), fn (string $connection) => $this->check(
                    $secrets[$connection],
                    $source,
                    fn (Secret $secret) => $this->databaseTargets($loader, $connection, $secret)
                ));
            }) && $passed;
        }

        if (! $passed) {
            $this->error('Some secrets could not be loaded.');

            return self::FAILURE;
        }

        $this->info('All secrets are available.');

        return self::SUCCESS;
    }

    protected function check(string $secretId, SecretSource $source, callable $targets): bool
    {
        return $this->attempt($secretId, function () use ($secretId, $source, $targets) {
            $secret = $source->get($secretId);
            $lines = $targets($secret);

            $this->info($secret->version === null ? $secretId : "{$secretId} (version {$secret->version})");

            foreach ($lines as $line) {
                $this->line("  {$line}");
            }

            return true;
        });
    }

    protected function generalTargets(Secret $secret): array
    {
        $lines = [];

        foreach ($secret->values as $key => $value) {
            $exported = ExportedEnv::accepts((string) $key, $value) && ! ExportedEnv::reserved((string) $key);
            $lines[] = $key.($exported ? ' (config and env)' : ' (config)');
        }

        return $lines;
    }

    protected function parameterTargets(Secret $secret): array
    {
        $files = $this->laravel->make(ConfigFiles::class);
        $strings = ExportedEnv::strings($secret->values);
        $lines = [];

        foreach (array_keys($secret->values) as $key) {
            $lines[] = "{$key} (version {$secret->versions[$key]})";

            if (! isset($strings[$key])) {
                continue;
            }

            $paths = array_keys($files->resolve([$key => $strings[$key]]));

            foreach ($paths ?: ["no config file reads it, use config('{$key}')"] as $path) {
                $lines[] = "  -> {$path}";
            }
        }

        return $lines;
    }

    protected function databaseTargets(SecretsLoader $loader, string $connection, Secret $secret): array
    {
        $paths = array_keys($loader->databasePaths($connection, $secret->values));

        return $paths ?: throw new \UnexpectedValueException(
            'The secret has none of the expected keys: username, password, host, port.'
        );
    }

    private function all(array $items, callable $callback): bool
    {
        $passed = true;

        foreach ($items as $item) {
            $passed = $callback($item) && $passed;
        }

        return $passed;
    }

    private function attempt(string $name, callable $callback): bool
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            $this->error("{$name}: {$e->getMessage()}");

            return false;
        }
    }
}
