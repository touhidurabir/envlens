<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Analysis;

enum FindingCode: string
{
    case EnvOutsideConfig = 'env-outside-config';
    case MissingRequired = 'missing-required';
    case EmptyValue = 'empty-value';
    case DynamicKey = 'dynamic-key';
    case DuplicateKey = 'duplicate-key';
    case UnusedKey = 'unused-key';
    case MissingWithDefault = 'missing-with-default';
    case MissingOptional = 'missing-optional';
    case Syntax = 'syntax';
    case NoExample = 'no-example';
    case ExampleDrift = 'example-drift';
    case ScanWarning = 'scan-warning';
    case ExampleSecret = 'example-secret';
    case UndeclaredKey = 'undeclared-key';
    case StaleBaseline = 'stale-baseline';
    case EnvTracked = 'env-tracked';
    case EnvNotIgnored = 'env-not-ignored';
    case ExampleMatchesEnv = 'example-matches-env';
    case SecretInFrontend = 'secret-in-frontend';
    case EnvPermissions = 'env-permissions';
    case HistorySecret = 'history-secret';
    case HistoryIncomplete = 'history-incomplete';

    public function severity(): Severity
    {
        return match ($this) {
            self::EnvTracked, self::EnvNotIgnored, self::SecretInFrontend, self::EnvOutsideConfig, self::MissingRequired, self::Syntax, self::UndeclaredKey => Severity::Error,
            self::EmptyValue, self::DynamicKey, self::DuplicateKey, self::NoExample, self::ExampleDrift, self::ScanWarning, self::ExampleSecret, self::ExampleMatchesEnv, self::EnvPermissions, self::HistorySecret, self::HistoryIncomplete => Severity::Warning,
            self::UnusedKey, self::MissingWithDefault, self::MissingOptional, self::StaleBaseline => Severity::Info,
        };
    }

    /** Fix order: lower comes first. Broken files and missing required keys before tidy-ups. */
    public function priority(): int
    {
        return match ($this) {
            self::EnvTracked => 0,
            self::EnvNotIgnored => 1,
            self::ExampleSecret => 2,
            self::SecretInFrontend => 3,
            self::ExampleMatchesEnv => 4,
            self::HistorySecret => 5,
            self::Syntax => 6,
            self::MissingRequired, self::UndeclaredKey => 7,
            self::EmptyValue => 8,
            self::EnvOutsideConfig => 9,
            self::DuplicateKey => 10,
            self::NoExample => 11,
            self::ExampleDrift => 12,
            self::EnvPermissions => 13,
            self::HistoryIncomplete => 14,
            self::DynamicKey => 15,
            self::ScanWarning => 16,
            self::UnusedKey => 17,
            self::MissingOptional => 18,
            self::MissingWithDefault => 19,
            self::StaleBaseline => 20,
        };
    }

    /** One sentence on what the finding means, for the audit legend. */
    public function meaning(): string
    {
        return match ($this) {
            self::EnvTracked => 'git tracks the env file, so every secret in it is committed',
            self::EnvNotIgnored => 'git does not ignore the env file, so one git add can commit every secret in it',
            self::ExampleSecret => 'a sensitive key has a real-looking value in a committed file (the example, or another tracked env file)',
            self::SecretInFrontend => 'a secret in a key the frontend build ships to the browser (VITE_*, MIX_*)',
            self::ExampleMatchesEnv => 'a sensitive key has the same value in the env file and the example file: a copied secret, or filler never replaced',
            self::Syntax => 'a line in the env file could not be parsed',
            self::UndeclaredKey => 'config reads it with no default, but the example file does not list it',
            self::MissingRequired => 'config reads it with no default, it is declared required, and the file lacks it',
            self::EmptyValue => "set but empty: env() returns '' and the config default is not used",
            self::EnvOutsideConfig => 'env() called outside config/; it returns null once config is cached',
            self::DuplicateKey => 'defined more than once; the last one wins',
            self::NoExample => 'no example file tells teammates which keys to set',
            self::ExampleDrift => 'in the env file or the example file, but not both',
            self::EnvPermissions => 'other users on this machine can read or change the env file',
            self::HistorySecret => 'a sensitive value was committed in an env file at some point in git history',
            self::HistoryIncomplete => '--git-history could not see part of the history (a shallow clone, or objects it could not read)',
            self::DynamicKey => 'env() with a key built at runtime, which cannot be checked statically',
            self::ScanWarning => 'a PHP file could not be scanned',
            self::UnusedKey => 'defined, but nothing reads it',
            self::MissingOptional => 'not set and read without a default, but not declared required',
            self::MissingWithDefault => 'not set; config falls back to its default (usually fine)',
            self::StaleBaseline => 'accepted in the baseline, but no longer reported',
        };
    }
}
