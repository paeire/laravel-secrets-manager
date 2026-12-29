<?php

namespace Paeire\LaravelSecretsManager;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Arr;

class ConfigFiles
{
    public function __construct(protected Application $app)
    {
    }

    public function resolve(#[\SensitiveParameter] array $env): array
    {
        $names = array_keys($env);
        $resolved = [];

        foreach ($this->files() as $key => $file) {
            $used = array_intersect_key($env, array_flip($this->mentioned($file, array_map('strval', $names))));

            if ($used === []) {
                continue;
            }

            if ($this->declaresSymbols($file)) {
                throw new \UnexpectedValueException(
                    "Config file [{$key}] reads parameters but declares functions or classes, so it can't be evaluated again."
                );
            }

            $values = $this->evaluate($file, $used);

            if ($values === null) {
                throw new \UnexpectedValueException("Config file [{$key}] failed when it was evaluated with the parameters.");
            }

            $references = array_filter([
                $this->evaluate($file, array_fill_keys(array_keys($used), null)),
                $this->evaluate($file, array_fill_keys(array_keys($used), 'secrets-'.bin2hex(random_bytes(8)))),
            ], 'is_array');

            if (count($references) < 2) {
                $references[] = $this->evaluate($file, [])
                    ?? throw new \UnexpectedValueException(
                        "Config file [{$key}] failed when it was evaluated without the parameters, so they can't be applied."
                    );
            }

            foreach ($values as $path => $value) {
                if (is_object($value)) {
                    continue;
                }

                foreach ($references as $reference) {
                    if (! array_key_exists($path, $reference) || $reference[$path] !== $value) {
                        $resolved["{$key}.{$path}"] = $value;

                        break;
                    }
                }
            }
        }

        return $resolved;
    }

    protected function files(): array
    {
        $base = dirname((new \ReflectionClass(LoadConfiguration::class))->getFileName(), 5).'/config';
        $files = [];

        foreach ([$base, $this->app->configPath()] as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            foreach ((new Filesystem())->allFiles($directory) as $file) {
                if ($file->getExtension() === 'php') {
                    $key = str_replace(['/', '\\'], '.', substr($file->getRelativePathname(), 0, -4));
                    $files[$key] = $file->getPathname();
                }
            }
        }

        unset($files['secrets']);

        return $files;
    }

    protected function mentioned(string $file, array $names): array
    {
        $contents = (string) file_get_contents($file);

        return array_filter(
            $names,
            fn ($name) => str_contains($contents, "'{$name}'") || str_contains($contents, "\"{$name}\"")
        );
    }

    protected function declaresSymbols(string $file): bool
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize((string) file_get_contents($file)),
            fn ($token) => ! $token->isIgnorable() && $token->text !== '&'
        ));

        foreach ($tokens as $token) {
            if ($token->is(T_STRING) && in_array(strtolower($token->text), ['function_exists', 'class_exists'], true)) {
                return false;
            }
        }

        for ($index = 0; $index < count($tokens); $index++) {
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if (! $tokens[$index]->is([T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])
                || $previous?->is([T_USE, T_DOUBLE_COLON])) {
                continue;
            }

            if ($next?->is(T_STRING)) {
                return true;
            }

            if ($tokens[$index]->is(T_CLASS)) {
                $index = $this->endOfBody($tokens, $index);
            }
        }

        return false;
    }

    private function endOfBody(array $tokens, int $index): int
    {
        for ($depth = 0; $index < count($tokens); $index++) {
            if (str_ends_with($tokens[$index]->text, '{')) {
                $depth++;
            } elseif ($tokens[$index]->text === '}' && --$depth === 0) {
                break;
            }
        }

        return $index;
    }

    protected function evaluate(string $file, #[\SensitiveParameter] array $env): ?array
    {
        try {
            $config = ExportedEnv::with($env, static fn () => require $file);

            return is_array($config) ? Arr::dot($config) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
