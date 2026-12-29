<?php

namespace Paeire\LaravelSecretsManager\Tests;

use Paeire\LaravelSecretsManager\Tests\Fakes\AwsMock;
use Paeire\LaravelSecretsManager\Tests\Fakes\FakeSecretsServiceProvider;

class MultipleSecretsTest extends TestCase
{
    public function test_general_secrets_are_applied_in_order(): void
    {
        config()->set(['secrets.full_config' => true, 'secrets.secret_id' => 'shared, app']);
        FakeSecretsServiceProvider::$secrets = [
            'shared' => ['services.a.key' => 'shared', 'services.b.key' => 'shared'],
            'app' => ['services.b.key' => 'app'],
        ];

        $this->registerSecrets();

        $this->assertSame('shared', config('services.a.key'));
        $this->assertSame('app', config('services.b.key'));
    }

    public function test_one_failure_does_not_stop_the_others(): void
    {
        config()->set(['secrets.full_config' => true, 'secrets.secret_id' => ['missing', 'app']]);
        FakeSecretsServiceProvider::$secrets = ['app' => ['services.b.key' => 'app']];

        $this->registerSecrets();

        $this->assertSame('app', config('services.b.key'));
    }

    public function test_an_outage_is_not_waited_for_twice(): void
    {
        config()->set(['secrets.full_config' => true, 'secrets.secret_id' => 'one,two']);
        FakeSecretsServiceProvider::$secrets = ['one' => AwsMock::timeout(), 'two' => ['services.b.key' => 'app']];

        $this->registerSecrets();
        $this->assertSame(1, FakeSecretsServiceProvider::$fetchCount);

        FakeSecretsServiceProvider::$secrets['one'] = ['services.a.key' => 'back'];
        $this->registerSecrets();
        $this->assertSame('back', config('services.a.key'));
        $this->assertSame('app', config('services.b.key'));
    }

    public function test_each_connection_gets_its_secret(): void
    {
        $mysql = config('database.connections.mysql');
        config()->set([
            'secrets.rds_rotation' => true,
            'secrets.rds_read_write' => true,
            'secrets.rds_secrets' => 'pgsql=prod/db=main, reporting=prod/reporting',
            'database.connections.reporting' => ['driver' => 'mysql'],
        ]);
        FakeSecretsServiceProvider::$secrets = [
            'prod/db=main' => ['username' => 'app', 'password' => 'one', 'host' => 'pg', 'port' => 5432],
            'prod/reporting' => ['password' => 'two', 'host' => 'my'],
        ];

        $this->registerSecrets();

        $this->assertSame('one', config('database.connections.pgsql.password'));
        $this->assertSame('pg', config('database.connections.pgsql.read.host'));
        $this->assertSame(5432, config('database.connections.pgsql.port'));
        $this->assertSame('two', config('database.connections.reporting.password'));
        $this->assertSame('my', config('database.connections.reporting.write.host'));
        $this->assertSame($mysql, config('database.connections.mysql'));
    }

    public function test_a_shared_secret_is_fetched_once(): void
    {
        config()->set([
            'secrets.rds_rotation' => true,
            'secrets.rds_secrets' => ['mysql' => 'shared', 'pgsql' => 'shared'],
        ]);
        FakeSecretsServiceProvider::$secrets = ['shared' => ['password' => 'one']];

        $this->registerSecrets();

        $this->assertSame('one', config('database.connections.pgsql.password'));
        $this->assertSame(1, FakeSecretsServiceProvider::$fetchCount);
    }

    public function test_unknown_connection_fails(): void
    {
        config()->set([
            'secrets.rds_rotation' => true,
            'secrets.throw_on_failure' => true,
            'secrets.rds_secrets' => 'typo=shared',
        ]);
        FakeSecretsServiceProvider::$secrets = ['shared' => ['password' => 'one']];

        $this->expectExceptionMessage('Database connection [typo] is not defined.');
        $this->registerSecrets();
    }

    public function test_malformed_map_fails(): void
    {
        config()->set([
            'secrets.rds_rotation' => true,
            'secrets.throw_on_failure' => true,
            'secrets.rds_secrets' => 'prod/db',
        ]);

        $this->expectExceptionMessage('RDS_SECRETS must look like');
        $this->registerSecrets();
    }

    public function test_published_config_from_an_older_version_gets_the_new_defaults(): void
    {
        config()->set('secrets', ['cache' => ['enabled' => true, 'store' => 'array', 'ttl' => 10]]);

        $this->registerSecrets();

        $this->assertSame(['enabled' => true, 'store' => 'array', 'ttl' => 10, 'stale' => 86400], config('secrets.cache'));
        $this->assertSame(5, config('secrets.timeout'));
    }
}
