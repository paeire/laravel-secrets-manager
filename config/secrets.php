<?php

return [
    // Load a "full config" secret whose JSON keys are Laravel config paths
    // (e.g. "database.connections.mysql.host") and apply them via config()->set().
    'full_config' => env('FULL_CONFIG', false),
    'secret_id' => env('AWS_SECRET_ID', 'laravel-prod-secrets'),

    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),

    // Load an AWS RDS rotation secret (username/password/host/port) and map it
    // onto the mysql connection.
    'rds_rotation' => env('RDS_ROTATION', false),
    'rds_secret_id' => env('AWS_SECRET_ID_RDS', 'laravel-prod-secrets'),

    // Mirror the resolved host onto the read/write connection arrays.
    'rds_read_write' => env('RDS_READ_WRITE', false),

    // When true, a failure to load secrets re-throws instead of only logging.
    // Enable this when secrets are mandatory and you prefer to fail fast.
    'throw_on_failure' => env('SECRETS_THROW_ON_FAILURE', false),

    // Cache for GENERAL secrets (full_config). These change rarely, so caching
    // avoids hitting AWS on every boot.
    // Caveat: if your cache store itself depends on a secret loaded here (e.g.
    // a Redis password), use a self-contained store such as 'file', or leave
    // caching disabled, to avoid a chicken-and-egg bootstrap problem.
    'cache' => [
        'enabled' => env('SECRETS_CACHE', false),
        'store' => env('SECRETS_CACHE_STORE'), // null = default cache store
        'ttl' => env('SECRETS_CACHE_TTL', 300), // seconds
    ],

    // Cache for DATABASE secrets (RDS rotation). Disabled by default on purpose:
    // rotation needs freshness, and a cached, rotated password would break auth.
    'rds_cache' => [
        'enabled' => env('SECRETS_RDS_CACHE', false),
        'store' => env('SECRETS_RDS_CACHE_STORE'),
        'ttl' => env('SECRETS_RDS_CACHE_TTL', 60),
    ],
];
