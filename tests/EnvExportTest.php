<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Paeire\LaravelSecretsManager\Tests\Fakes\FakeSecretsServiceProvider;

class EnvExportTest extends TestCase
{
    public function test_config_paths_are_not_exported_to_the_environment(): void
    {
        config()->set('secrets.full_config', true);
        config()->set('secrets.secret_id', 'app-secret');

        FakeSecretsServiceProvider::$secrets = [
            'app-secret' => ['services.stripe.key' => 'sk_test_123'],
        ];

        $this->registerSecrets();

        $this->assertSame('sk_test_123', config('services.stripe.key'));
        $this->assertFalse(getenv('services.stripe.key'));
        $this->assertArrayNotHasKey('services.stripe.key', $_ENV);
        $this->assertArrayNotHasKey('services.stripe.key', $_SERVER);
    }
}
