# Changelog

All notable changes to `paeire/laravel-secrets-manager` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.4.0-beta.1] - 2026-12-28

### Added

- Parameter Store support: `PARAMETER_STORE` and `PARAMETER_STORE_PATH` load every parameter under
  a path, so a deploy no longer needs to download them to a `.env` file.
- Parameters with `.env` names, such as `DB_PASSWORD`, are applied to the config files that read
  them, also with `config:cache`.
- The boot stops if Parameter Store can't be loaded. Set `PARAMETER_STORE_REQUIRED=false` to only log.
- Time limits and retries for AWS calls: `SECRETS_CONNECT_TIMEOUT`, `SECRETS_TIMEOUT` and
  `SECRETS_RETRIES`.
- When AWS is not available, an enabled cache serves its last encrypted copy for up to
  `SECRETS_CACHE_STALE` or `SECRETS_RDS_CACHE_STALE` seconds.
- Several general secrets in `AWS_SECRET_ID`, separated by commas.
- `RDS_SECRETS` loads a secret for each database connection, not only `mysql`.
- `secrets:check` shows which secrets load, their version and the keys they set.
- `Secrets::fake()` for tests.

### Changed

- AWS calls time out after 5 seconds and are retried twice. Before, there was no time limit.
- After one AWS outage in a boot, the remaining secrets are not requested.
- Without `SECRETS_CACHE_STORE`, the cache uses its own files in
  `storage/framework/cache/secrets` instead of the default store.
- The AWS call moved from `SecretsServiceProvider` to `AwsSecretSource`. Classes that extend the
  provider to override `fetchSecret()` or `makeClient()` must bind `SecretSource` instead.
- Names the system depends on, such as `PATH`, `HTTPS_PROXY` or `AWS_ENDPOINT_URL`, are no longer
  exported to the environment. They are still available with `config()`.
- `secrets:refresh` without options deletes every file in the private cache.

### Fixed

- `SECRETS_CACHE` and `SECRETS_RDS_CACHE` had no effect in a regular app. If you have them set to
  `true`, a changed secret now takes up to the TTL to arrive, or run `php artisan secrets:refresh`.

## [1.3.1] - 2026-12-28

### Fixed

- Secret loading is skipped only when the command itself is `config:cache` or `optimize`, not when
  an argument has that name.

### Security

- Further hardened config and secrets caching. Upgrade and run `php artisan config:cache` again.

## [1.3.0] - 2026-12-28

### Added

- Laravel 13 support. CI runs PHP 8.2 to 8.5 and Laravel 10 to 13.

### Changed

- Secrets are loaded on every boot, not from the cached config. AWS credentials must come from an
  IAM role or real environment variables when the config is cached.
- Only flat keys are exported to the environment. Read config paths with `config()`.
- Empty, binary or non-JSON secrets count as load failures.
- `secrets:refresh` exits with code 1 when an enabled cache can't be cleared.

### Security

- Hardened config and secrets caching. Upgrade and run `php artisan config:cache` again.
