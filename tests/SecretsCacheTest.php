<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Illuminate\Support\Facades\Crypt;
use Paeire\LaravelSecretsManager\SecretsCache;
use PHPUnit\Framework\Attributes\DataProvider;

class SecretsCacheTest extends TestCase
{
    private const CONFIG = ['enabled' => true, 'store' => 'array', 'ttl' => 300];

    private int $calls = 0;

    public function test_cached_secret_is_not_stored_in_plain_text(): void
    {
        $this->remember();

        $stored = cache()->store('array')->get('key');

        $this->assertIsString($stored);
        $this->assertStringNotContainsString('sekret', $stored);
        $this->assertStringNotContainsString('sekret', (string) base64_decode($stored));
        $this->assertSame(['password' => 'sekret'], $this->remember());
        $this->assertSame(1, $this->calls);
    }

    public function test_planted_plain_entry_is_ignored(): void
    {
        cache()->store('array')->put('key', ['password' => 'planted'], 300);

        $this->assertSame(['password' => 'sekret'], $this->remember());
        $this->assertIsString(cache()->store('array')->get('key'));
    }

    public function test_entry_written_with_another_key_is_fetched_again(): void
    {
        $this->remember();
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));

        $this->assertSame(['password' => 'sekret'], $this->remember());
        $this->assertSame(2, $this->calls);
    }

    public function test_nothing_is_cached_without_an_app_key(): void
    {
        config()->set('app.key', null);

        $this->assertSame(['password' => 'sekret'], $this->remember());
        $this->assertNull(cache()->store('array')->get('key'));
    }

    public function test_failed_fetch_is_not_repeated(): void
    {
        $calls = 0;

        try {
            $this->app->make(SecretsCache::class)->remember('key', self::CONFIG, function () use (&$calls) {
                $calls++;

                throw new \RuntimeException('boom');
            });
            $this->fail();
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(1, $calls);
    }

    public static function foreignEntries(): array
    {
        return [
            'app array' => [fn () => encrypt(['password' => 'planted'])],
            'app json' => [fn () => Crypt::encryptString('{"key":"key","secret":{"password":"planted"}}')],
            'another entry' => [function () {
                app(SecretsCache::class)->remember('other', self::CONFIG, fn () => ['password' => 'planted']);

                return cache()->store('array')->get('other');
            }],
        ];
    }

    #[DataProvider('foreignEntries')]
    public function test_entries_encrypted_for_something_else_are_ignored(callable $payload): void
    {
        cache()->store('array')->put('key', $payload(), 300);

        $this->assertSame(['password' => 'sekret'], $this->remember());
        $this->assertSame(1, $this->calls);
    }

    public function test_types_survive_the_cache(): void
    {
        $secret = ['i' => 1, 'f' => 1.0, 'b' => false, 'n' => null, 'a' => ['x' => 'é/']];
        $cache = $this->app->make(SecretsCache::class);

        $cache->remember('types', self::CONFIG, fn () => $secret);

        $this->assertSame($secret, $cache->remember('types', self::CONFIG, fn () => []));
    }

    private function remember(): array
    {
        return $this->app->make(SecretsCache::class)->remember('key', self::CONFIG, function () {
            $this->calls++;

            return ['password' => 'sekret'];
        });
    }
}
