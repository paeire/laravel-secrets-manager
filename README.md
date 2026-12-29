# Laravel Secrets Manager

Load secrets from [AWS Secrets Manager](https://aws.amazon.com/secrets-manager/) and
[Parameter Store](https://docs.aws.amazon.com/systems-manager/latest/userguide/systems-manager-parameter-store.html)
into Laravel's configuration at boot before the database (or anything else) is used, without
writing them to a `.env` file. It
supports general "full config" secrets and RDS rotation secrets for any database connection,
an encrypted cache that survives AWS outages, and commands to check and refresh them.

## Requirements

- PHP 8.2+
- Laravel 10, 11, 12 or 13 (Laravel 13 needs PHP 8.3+)
- AWS credentials available through the standard
  [AWS credential provider chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials.html)
  (IAM role, `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`, etc.)
- The IAM principal needs `secretsmanager:GetSecretValue` on the secret(s) you load. For
  Parameter Store it needs `ssm:GetParametersByPath` on the path, and `kms:Decrypt` if the
  parameters are encrypted with your own KMS key.

## Installation

```bash
composer require paeire/laravel-secrets-manager
```

The service provider is auto-discovered. Optionally publish the config:

```bash
php artisan vendor:publish --tag=secrets-config
```

## How it works

Secrets are loaded in the provider's `register()` which runs after Laravel loads its
configuration but before any service (database, cache, mail, ...) is resolved. Values are
written with `config()->set()`, so they override whatever `config/*.php` produced from
`.env`, regardless of when the connection is first used.

## Configuration

All settings are driven by environment variables (see `config/secrets.php`):

| Variable | Default | Description |
| --- | --- | --- |
| `FULL_CONFIG` | `false` | Enable the general secret loader. |
| `AWS_SECRET_ID` | `laravel-prod-secrets` | Secret id for the general loader, or several separated by commas. |
| `PARAMETER_STORE` | `false` | Enable the Parameter Store loader. |
| `PARAMETER_STORE_PATH` | _(empty)_ | Path to load, such as `/my-app/production`, or several separated by commas. |
| `PARAMETER_STORE_REQUIRED` | `true` | Stop the boot if the parameters can't be loaded. |
| `AWS_DEFAULT_REGION` | `us-east-1` | AWS region. |
| `SECRETS_CONNECT_TIMEOUT` | `2` | Seconds to wait for a connection to AWS, per attempt. |
| `SECRETS_TIMEOUT` | `5` | Seconds to wait for the whole response, per attempt. |
| `SECRETS_RETRIES` | `2` | Extra attempts after a failed one. |
| `RDS_ROTATION` | `false` | Enable the RDS rotation loader. |
| `AWS_SECRET_ID_RDS` | `laravel-prod-secrets` | Secret id for the RDS loader. |
| `RDS_SECRETS` | _(empty)_ | Secret for each connection, as `connection=secret-id` pairs separated by commas. Replaces `AWS_SECRET_ID_RDS`. |
| `RDS_READ_WRITE` | `false` | Mirror the resolved host onto the read/write settings of every connection loaded. |
| `SECRETS_THROW_ON_FAILURE` | `false` | Re-throw on load failure instead of only logging. |
| `SECRETS_CACHE` | `false` | Cache the general secret and Parameter Store. |
| `SECRETS_CACHE_STORE` | _(private files)_ | Cache store for both. |
| `SECRETS_CACHE_TTL` | `300` | Seconds before they are read from AWS again. |
| `SECRETS_CACHE_STALE` | `86400` | Extra seconds the last copy can be used if AWS is not available. |
| `SECRETS_RDS_CACHE` | `false` | Cache the RDS secret (off by default). |
| `SECRETS_RDS_CACHE_STORE` | _(private files)_ | Cache store for the RDS secret. |
| `SECRETS_RDS_CACHE_TTL` | `60` | Seconds before the RDS secret is read from AWS again. |
| `SECRETS_RDS_CACHE_STALE` | `86400` | Same as `SECRETS_CACHE_STALE`, for the RDS secret. |

With the default limits, a boot waits about 15 seconds for Secrets Manager at worst, plus the
pauses between attempts and the time the SDK needs to find credentials. If AWS does not answer
for one secret, the rest are not tried in that boot. `SECRETS_RETRIES` takes precedence over the
SDK's `AWS_MAX_ATTEMPTS` and `AWS_RETRY_MODE`. A limit of `0` seconds means no limit, and a value
that is not a number is replaced by the default.

These settings do not apply if your app binds its own `SecretsManagerClient` or `SsmClient` in
the container.

### Mode 1 Full config

Set `FULL_CONFIG=true`. Each key in the secret's JSON is applied to the config
repository. Flat variable names are also exported to the process environment:

- Keys that are **Laravel config paths** (e.g. `database.connections.mysql.host`) override
  that config value directly and are not exported, so child processes don't inherit them.
- Keys that are **flat variable names** (e.g. `RECAPTCHA_SECRET_KEY`) are reachable
  through `env('RECAPTCHA_SECRET_KEY')` as well as `config('RECAPTCHA_SECRET_KEY')`. Names the
  system depends on, such as `PATH`, `HTTPS_PROXY` or `AWS_ENDPOINT_URL`, are not exported.

```json
{
    "database.connections.mysql.host": "10.0.0.5",
    "database.connections.mysql.password": "s3cr3t",
    "RECAPTCHA_SECRET_KEY": "6Lfz...",
    "services.stripe.key": "sk_live_..."
}
```

> Only scalar values are exported to `env()`; structured (array) values are applied to
> `config()` only, since environment variables can't hold them.

To load several secrets, separate them with commas. They are applied in order, so the last one
wins when two share a key:

```dotenv
AWS_SECRET_ID=shared/services,my-app/production
```

### Mode 2 Parameter Store

Loads every parameter under a path, including `SecureString` ones, which arrive decrypted:

```dotenv
PARAMETER_STORE=true
PARAMETER_STORE_PATH=/my-app/production
SECRETS_CACHE=true
```

The path is removed from the name and the remaining slashes become dots:

| Parameter | Applied to |
| --- | --- |
| `/my-app/production/services/stripe/key` | `config('services.stripe.key')` |
| `/my-app/production/services.stripe.key` | `config('services.stripe.key')` |
| `/my-app/production/DB_PASSWORD` | [the config that reads it](#names-like-db_password), and `config('DB_PASSWORD')` |

- `true`, `false`, `null` and `empty` are converted as in a `.env` file. A `StringList` becomes
  an array.
- With several paths, the last one wins when two share a name.
- A path without parameters counts as a failure.
- If the parameters can't be loaded, the app does not start. Maintenance commands such as `down`,
  `package:discover`, `config:clear` and `secrets:refresh` still run.
- Parameters are not exported to the environment, so child processes don't inherit them.

Anyone who can write to a path you load can change any setting of your app. Give each app its own
path and limit `ssm:PutParameter` on it.

Turn the cache on in production. AWS returns up to 10 parameters per call and allows
[40 calls per second](https://docs.aws.amazon.com/general/latest/gr/ssm.html) by default for the
whole account and region. Without the cache, every request to your app makes those calls.

### Names like `DB_PASSWORD`

Names from a `.env` file work without extra setup. The package finds the `config/*.php` files that
read each name with `env()` and applies the result, including casts, defaults and your own names.
It works with `config:cache` too.

- Write the name as a plain string: `env('DB_PASSWORD')`. Names built at runtime are not found.
- Those files run a few extra times on each boot, so they should only return configuration. If one
  declares a function or class, the boot stops with an error that names it. Files they include
  are not checked, so load helpers with `require_once`.
- `env('DB_PASSWORD')` outside the config files returns nothing. Use `config()`, as Laravel
  recommends.
- `APP_ENV` and `APP_TIMEZONE` are used before the parameters are loaded. Keep them in `.env`.
- If a config file combines a parameter with a value from `.env`, and the config is cached, that
  other value must be a real environment variable or a parameter too.
- A parameter named after the config path wins over one with a `.env` name.

`php artisan secrets:check` shows where each name ends up.

### Replacing a deploy script that writes `.env`

1. Keep in `.env`, or in real environment variables, what is not secret: `PARAMETER_STORE`,
   `PARAMETER_STORE_PATH`, `AWS_DEFAULT_REGION`, `APP_ENV` and so on.
2. Give the server an IAM role that can read the path.
3. Run `php artisan secrets:check` and confirm where each name goes.
4. Remove the step that downloads the secrets.

`APP_KEY` can be a parameter too, but the cache needs it in the environment
to encrypt its copy. Without it nothing is cached.

### Mode 3 RDS rotation

Set `RDS_ROTATION=true`. The secret uses the standard AWS RDS rotation shape; only the
keys below are mapped onto `database.connections.mysql`, and any extra keys (`engine`,
`dbname`, `dbClusterIdentifier`, ...) are ignored:

```json
{
    "username": "admin",
    "password": "rotated-password",
    "host": "my-cluster.rds.amazonaws.com",
    "port": 3306
}
```

With `RDS_READ_WRITE=true`, the resolved host is also written to
`database.connections.mysql.read.host` and `...write.host`.

To use other connections, or more than one, give each its secret. The names must exist in
`config/database.php`:

```dotenv
RDS_ROTATION=true
RDS_SECRETS=pgsql=prod/main-db,reporting=prod/reporting-db
```

## Caching

Cached secrets are encrypted with your `APP_KEY`, and entries that were not written with
that key are ignored and fetched again. Without a valid `APP_KEY` in the environment
(for example, when the key itself comes from the secret) nothing is cached and every boot
calls AWS.

General secrets change rarely, so caching avoids an AWS call on every boot. A changed secret is
picked up when the TTL ends or after `secrets:refresh`.

RDS rotation secrets are **not cached by default** on purpose: until the TTL ends, a cached
password that was already rotated would break authentication.

### When AWS is not available

If AWS times out, returns a server error, throttles the call or the credentials can't be
obtained, the last cached copy is used for up to `SECRETS_CACHE_STALE` seconds after its TTL.
A line is written to the PHP error log, and AWS is tried again after 30 seconds. The copy is not
used when AWS answers that access is denied or that the secret does not exist. If there is no copy,
AWS is tried again after 10 seconds, so requests don't pile up waiting for it.

To read AWS on every boot and keep a copy only for outages, set the TTL to `0`:

```dotenv
SECRETS_RDS_CACHE=true
SECRETS_RDS_CACHE_TTL=0
```

### Where it is stored

By default, in encrypted files under `storage/framework/cache/secrets`. They are separate from
the app cache, so `cache:clear` does not delete them. Each server has its own files, so run
`secrets:refresh` on all of them. Without options it also deletes the copies of secrets you no
longer use. Run it as the same user as your web server, so both can write to them.

To share the cache between servers, set `SECRETS_CACHE_STORE` to a store from `config/cache.php`.

> **Caveat:** the store is used before the secrets are loaded. If it needs one of them, such as
> a Redis or database password, it can't be opened and every boot calls AWS. Stores registered
> with `Cache::extend()` are not available at that point either.

### Refreshing the cache

After rotating or changing a cached secret, clear the cache so it is re-fetched on the
next boot. This also deletes the copy kept for outages:

```bash
php artisan secrets:refresh               # clear everything
php artisan secrets:refresh --general     # only the general secret
php artisan secrets:refresh --parameters  # only Parameter Store
php artisan secrets:refresh --rds         # only the RDS secret
```

If caching is enabled and the store can't be reached, the command prints an error and
exits with code 1.

The command runs in its own process, so it invalidates the cache; the fresh values are
loaded on the next request/boot.

## Checking secrets before a deploy

```bash
php artisan secrets:check
```

It reads every enabled secret and parameter from AWS, skipping the cache, and shows its version
and the config keys it sets. Values are never printed. It exits with code 1 if any secret can't be read, points
to a connection that does not exist, or has none of the expected database keys.

## Config caching

`php artisan config:cache` and `php artisan optimize` skip secret loading, so secrets are
not written to `bootstrap/cache/config.php`. The cached file keeps only the settings of
this package, and the secrets are loaded into memory on every boot.

Keep in mind:

- This also covers `Artisan::call('config:cache')` and abbreviated names. If your app
  replaces Laravel's `config:cache` command with its own, check the generated file.
- Laravel does not read `.env` when the configuration is cached, so the AWS credentials
  must come from an IAM role or from real environment variables.
- `env('MY_SECRET')` inside a `config/*.php` file is not resolved from the secret. Use the
  config path as the key in the secret instead (e.g. `services.recaptcha.secret`). Parameter Store does not have this limit.

Earlier versions did write the secrets to that file. After upgrading, run
`php artisan config:cache` again and treat old build artifacts that include it as
sensitive.

## Failure handling

A secret that is empty, binary or not a JSON object counts as a failure.

If Parameter Store can't be loaded, the boot stops. Set `PARAMETER_STORE_REQUIRED=false` to only
log it.

A failure to load Secrets Manager is logged (without leaking values) and the app continues to
boot. Set `SECRETS_THROW_ON_FAILURE=true` to fail fast when secrets are mandatory. With
`SECRETS_THROW_ON_FAILURE=true`, Parameter Store always stops the boot too.

## Testing your app

`Secrets::fake()` applies the secrets you give it, without AWS and without the cache. Keep
`FULL_CONFIG`, `PARAMETER_STORE` and `RDS_ROTATION` set to `false` in `phpunit.xml`, so the app
does not call AWS when it boots, and enable them in the test:

```php
use Paeire\LaravelSecretsManager\Secrets;

config(['secrets.full_config' => true, 'secrets.secret_id' => 'my-app']);

$fake = Secrets::fake([
    'my-app' => ['services.stripe.key' => 'sk_test_123'],
]);

$this->assertSame(['my-app'], $fake->requested());
```

For Parameter Store, use the path as the key and the names without it:
`'/my-app/production' => ['DB_PASSWORD' => 'test']`. Use an exception as the value to simulate a
failure.

## Testing

```bash
composer install
composer test
```

## License

MIT
