<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Paeire\LaravelSecretsManager\Secrets;
use Paeire\LaravelSecretsManager\SecretsServiceProvider;

class SecretsFakeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        (new SecretsServiceProvider($this->app))->register();
    }

    public function test_fake_applies_secrets_without_aws_or_cache(): void
    {
        config()->set([
            'secrets.full_config' => true,
            'secrets.secret_id' => 'app',
            'secrets.rds_rotation' => true,
            'secrets.rds_secret_id' => 'db',
            'secrets.cache' => ['enabled' => true, 'store' => 'array', 'ttl' => 300],
        ]);

        $fake = Secrets::fake([
            'app' => ['services.stripe.key' => 'fake'],
            'db' => ['password' => 'fake-password'],
        ]);

        $this->assertSame('fake', config('services.stripe.key'));
        $this->assertSame('fake-password', config('database.connections.mysql.password'));
        $this->assertSame(['app', 'db'], $fake->requested());

        Secrets::fake(['app' => ['services.stripe.key' => 'other']]);
        $this->assertSame('other', config('services.stripe.key'));
    }

    public function test_fake_can_simulate_a_failure(): void
    {
        config()->set([
            'secrets.full_config' => true,
            'secrets.secret_id' => 'app',
            'secrets.throw_on_failure' => true,
        ]);

        $this->expectExceptionMessage('denied');
        Secrets::fake(['app' => new \RuntimeException('denied')]);
    }

    public function test_faked_environment_does_not_reach_the_next_application(): void
    {
        config()->set(['secrets.full_config' => true, 'secrets.secret_id' => 'app']);

        Secrets::fake(['app' => ['FAKED_FLAT_KEY' => 'fake']]);
        $this->assertSame('fake', env('FAKED_FLAT_KEY'));

        $this->refreshApplication();
        (new SecretsServiceProvider($this->app))->register();

        $this->assertNull(env('FAKED_FLAT_KEY'));
        $this->assertFalse(getenv('FAKED_FLAT_KEY'));
    }
}
