# Changelog

All notable changes to `paeire/laravel-secrets-manager` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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
