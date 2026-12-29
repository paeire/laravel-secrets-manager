<?php

namespace Paeire\LaravelSecretsManager;

final class ExportedEnv
{
    private const ORIGINALS = 'LARAVEL_SECRETS_MANAGER_ORIGINALS';

    private const RESERVED = '/^(PATH|LD_.*|DYLD_.*|PHPRC|PHP_INI_SCAN_DIR|(HTTP|HTTPS|ALL|NO)_PROXY|AWS_ENDPOINT_URL.*'
        .'|AWS_(CA_BUNDLE|CONFIG_FILE|SHARED_CREDENTIALS_FILE|PROFILE|EC2_METADATA_.*|CONTAINER_.*)'
        .'|CURL_CA_BUNDLE|SSL_CERT_(FILE|DIR)|HOME|TMPDIR|BASH_ENV|NODE_OPTIONS|GIT_SSH.*'
        .'|APP_(CONFIG|SERVICES|PACKAGES|ROUTES|EVENTS)_CACHE|HTTPS|HTTP_(HOST|X_FORWARDED_.*)|REMOTE_(ADDR|USER)|REQUEST_(URI|METHOD)|QUERY_STRING'
        .'|SERVER_(NAME|PORT)|SCRIPT_(NAME|FILENAME)|PHP_SELF|DOCUMENT_ROOT|ARGV|ARGC|LARAVEL_SECRETS_MANAGER_.*)$/i';

    private static array $original = [];

    private static bool $faked = false;

    public static function export(string $key, #[\SensitiveParameter] mixed $value): bool
    {
        if (! self::accepts($key, $value)) {
            return false;
        }

        if (self::reserved($key)) {
            error_log("[laravel-secrets-manager] [{$key}] is reserved, so it was not exported to the environment.");

            return false;
        }

        $string = self::string($value);

        self::adoptInherited();
        self::$original[$key] ??= self::read($key);
        self::write($key, [$string, $string, $string]);

        self::shareOriginals();

        return true;
    }

    public static function reserved(string $key): bool
    {
        return preg_match(self::RESERVED, $key) === 1;
    }

    public static function strings(#[\SensitiveParameter] array $values): array
    {
        $strings = [];

        foreach ($values as $key => $value) {
            if (self::accepts((string) $key, $value)) {
                $strings[$key] = $value === null ? 'null' : self::string($value);
            }
        }

        return $strings;
    }

    public static function accepts(string $key, #[\SensitiveParameter] mixed $value): bool
    {
        return ! is_array($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) === 1;
    }

    public static function without(callable $callback): mixed
    {
        self::adoptInherited();
        $exported = [];

        foreach (self::$original as $key => $original) {
            $exported[$key] = self::read($key);
            self::write($key, $original);
        }

        try {
            return $callback();
        } finally {
            foreach ($exported as $key => $values) {
                self::write($key, $values);
            }
        }
    }

    public static function with(#[\SensitiveParameter] array $values, callable $callback): mixed
    {
        $previous = [];

        foreach ($values as $key => $value) {
            $previous[$key] = self::read($key);
            self::write($key, [$value, $value, $value]);
        }

        try {
            return $callback();
        } finally {
            foreach ($previous as $key => $original) {
                self::write($key, $original);
            }
        }
    }

    public static function beginFake(): void
    {
        self::endFake();
        self::$faked = true;
    }

    public static function endFake(): void
    {
        if (! self::$faked) {
            return;
        }

        foreach (self::$original as $key => $original) {
            self::write($key, $original);
        }

        self::$original = [];
        self::write(self::ORIGINALS, [null, null, null]);
        self::$faked = false;
    }

    private static function shareOriginals(): void
    {
        $originals = json_encode(
            array_map(fn ($values) => $values[0] ?? $values[1] ?? $values[2], self::$original),
            JSON_INVALID_UTF8_SUBSTITUTE
        );

        self::write(self::ORIGINALS, [$originals, $originals, $originals]);
    }

    private static function adoptInherited(): void
    {
        $originals = json_decode((string) getenv(self::ORIGINALS), true);

        foreach (is_array($originals) ? $originals : [] as $key => $value) {
            self::$original[$key] ??= [$value, $value, $value];
        }
    }

    private static function string(#[\SensitiveParameter] mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_null($value) => '',
            default => (string) $value,
        };
    }

    private static function read(string $key): array
    {
        $value = getenv($key);

        return [$value === false ? null : $value, $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
    }

    private static function write(string $key, #[\SensitiveParameter] array $values): void
    {
        [$process, $env, $server] = $values;

        putenv($process === null ? $key : "{$key}={$process}");

        if ($env === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $env;
        }

        if ($server === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $server;
        }
    }
}
