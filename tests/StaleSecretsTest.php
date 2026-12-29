<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Illuminate\Support\Carbon;
use Paeire\LaravelSecretsManager\SecretsCache;
use Paeire\LaravelSecretsManager\Tests\Fakes\AwsMock;

class StaleSecretsTest extends TestCase
{
    private const CONFIG = ['enabled' => true, 'store' => 'array', 'ttl' => 300, 'stale' => 1000];

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-01-01 00:00:00');
        $this->remember(['password' => 'first']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_expired_copy_is_replaced_when_aws_answers(): void
    {
        $this->travelSeconds(299);
        $this->assertSame(['password' => 'first'], $this->remember(['password' => 'second']));

        $this->travelSeconds(1);
        $this->assertSame(['password' => 'second'], $this->remember(['password' => 'second']));
    }

    public function test_expired_copy_is_used_during_an_outage_and_aws_is_retried_after_a_pause(): void
    {
        $this->travelSeconds(300);
        $this->assertSame(['password' => 'first'], $this->remember(AwsMock::timeout()));
        $this->assertSame(['password' => 'first'], $this->remember(AwsMock::timeout()));
        $this->assertSame(2, $this->calls);

        $this->travelSeconds(30);
        $this->assertSame(['password' => 'second'], $this->remember(['password' => 'second']));
        $this->assertSame(3, $this->calls);
    }

    public function test_outage_does_not_extend_the_life_of_the_copy(): void
    {
        $this->travelSeconds(1290);
        $this->assertSame(['password' => 'first'], $this->remember(AwsMock::timeout()));

        $this->travelSeconds(10);
        $this->expectExceptionMessage('timed out');
        $this->remember(AwsMock::timeout());
    }

    public function test_copy_is_not_used_when_access_was_revoked(): void
    {
        $this->travelSeconds(300);

        $this->expectExceptionMessage('AccessDeniedException');
        $this->remember(AwsMock::error('AccessDeniedException', 400));
    }

    public function test_without_a_copy_aws_is_not_called_again_for_a_few_seconds(): void
    {
        $this->app->make(SecretsCache::class)->forget('key', self::CONFIG);

        foreach (['timed out', 'a moment ago'] as $message) {
            try {
                $this->remember(AwsMock::timeout());
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());

                continue;
            }

            $this->fail();
        }

        $this->assertSame(2, $this->calls);
        $this->travelSeconds(10);
        $this->assertSame(['password' => 'second'], $this->remember(['password' => 'second']));
    }

    private function travelSeconds(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    private function remember(array|\Throwable $result): array
    {
        return $this->app->make(SecretsCache::class)->remember('key', self::CONFIG, function () use ($result) {
            $this->calls++;

            return $result instanceof \Throwable ? throw $result : $result;
        });
    }
}
