<?php

declare(strict_types=1);

return [
    'files' => ['source' => '.env', 'example' => '.env.example'],
    // A config key read without a default (or with null) is only "required" when it is listed
    // in the example file or matches a glob here; otherwise a missing value is just informational.
    'required' => [],
    // Keys that are never required and that env:audit --ci never asks the example file to list, even
    // when config reads them with no default. Listed by default: stock Laravel reads these two for
    // optional mail providers. envlens.required beats this list.
    'optional' => ['POSTMARK_API_KEY', 'RESEND_API_KEY'],
    // Which keys hold secrets: their values are masked everywhere, never copied into the example file, and
    // reported when a real-looking value is committed. A key is sensitive when it is listed in `keys`
    // (exact names or globs, which beat `except`), or matches `patterns` and not `except`.
    'sensitive' => [
        // The VITE_/MIX_ globs keep frontend keys named like secrets sensitive despite the VITE_*_KEY exception.
        'keys' => ['APP_KEY', 'APP_PREVIOUS_KEYS', 'PASSWORD', 'SECRET', 'TOKEN', 'BEARER', 'VITE_*SECRET*', 'VITE_*PRIVATE*', 'MIX_*SECRET*', 'MIX_*PRIVATE*'],
        'patterns' => ['*_KEY', '*SECRET*', '*PASSWORD*', '*PASSWD*', '*_PASS', '*_PW', '*_PWD', '*_TOKEN', '*_TOKEN_*', '*_PRIVATE*', '*_DSN', '*_CREDENTIALS*', '*_SALT', '*_PASSPHRASE', '*_AUTH', '*_WEBHOOK*', '*APIKEY', '*_KEY_*', '*_BEARER', '*AUTH_HEADER*', '*_CONNECTION_STRING', '*_PAT'],
        'except' => ['*_PUBLIC_KEY', 'VITE_*_KEY', 'AUTH_PASSWORD_*', '*_TOKEN_TABLE', '*_TOKEN_TTL', '*_TOKEN_LIFETIME', '*_TOKEN_PREFIX', '*_KEY_PREFIX'],
        // Also treat a value as a secret, under any key name, when it has the shape of a well-known one:
        // a PEM private key, Stripe, GitHub, AWS, Slack, Google, OpenAI, Anthropic, SendGrid, a JWT, or a
        // connection string with Password= / AccountKey=.
        'detect_values' => true,
        // Keys the frontend build copies into public JavaScript. One that is sensitive, or references a
        // sensitive ${KEY}, is a secret-in-frontend error. Keys in `except` (VITE_*_KEY) are left alone.
        'frontend' => ['VITE_*', 'MIX_*'],
    ],
    'scan' => [
        'config_paths' => ['config'], // relative to the project base path, or absolute
        'code_paths' => ['app', 'routes', 'database', 'resources/views', 'bootstrap'],
        'exclude' => ['vendor', 'storage', 'node_modules', 'bootstrap/cache'],
        'allow_env_outside_config' => [], // globs of relative file paths
    ],
    'cleanup' => ['keep' => [
        'VITE_*', 'SAIL_*', 'WWWUSER', 'WWWGROUP', 'FORWARD_*', 'PHP_CLI_SERVER_WORKERS',
        'APP_RUNNING_IN_CONSOLE', 'APP_*_CACHE', 'APP_BASE_PATH', 'LARAVEL_*',
    ]],
    'write' => [
        'backup' => true,
        // Relative to the project base path, or absolute. Created 0700 with a .gitignore that ignores it.
        'backup_path' => 'storage/envlens/backups',
        // Backups kept of each file; older ones are deleted after a write. 0 keeps them all.
        'keep_backups' => 10,
        'group_by_prefix' => true,
        'header_comment' => true,
        'remove_attached_comments' => true,
    ],
    // Keys that never get a config-default placeholder in env:generate / env:sync.
    'generate' => ['skip_defaults' => ['APP_ENV', 'APP_DEBUG']],
    'production_environments' => ['production'],
    'ci' => [
        // Keys whose non-empty value in the example file is intended, so it is not reported as example-secret.
        'allow_values' => [],
        // Committed env files whose values are intended (test and CI env files with a generated APP_KEY), so
        // neither example-secret nor --git-history checks them. Globs, matched against the path or file name.
        'allow_files' => ['.env.testing', '.env.dusk*', '.env.ci'],
    ],
];
