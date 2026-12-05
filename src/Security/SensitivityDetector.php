<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Security;

use Touhidurabir\EnvLens\Support\Glob;

final class SensitivityDetector
{
    /** scheme://user:password@host: a connection string carrying credentials (possessive: linear on long values). */
    private const CREDENTIAL_URL = '#^[a-z][a-z0-9+.-]*+://[^/@\s:]*+:([^/@\s]++)@#i';

    /** The secret part of an ADO / Azure connection string. */
    private const CREDENTIAL_PAIR = '/(?:^|;)\s*+(?:Password|Pwd|AccountKey|SharedAccessKey)\s*+=\s*+([^;]*+)/i';

    private const PLACEHOLDERS = ['null', '(null)', 'empty', '(empty)', 'true', 'false', 'root', 'admin', 'test', 'homestead', 'laravel', 'sail', 'forge', 'dummy', 'none', 'todo', 'tbd', 'n/a', 'postgres', 'mysql', 'redis', 'guest', 'pass', 'pwd'];

    private const PLACEHOLDER_WORDS = ['password', 'secret', 'replace', 'random', 'example', 'change', 'your', 'placeholder', 'abcdef'];

    /** Filler words that still mark a value in a known secret format as filler (`AKIA...EXAMPLE`, `sk-your-key`). */
    private const KNOWN_SECRET_FILLER_WORDS = ['example', 'your', 'placeholder', 'replace', 'change'];

    /** Past this length only the cheap PEM check runs, so a huge value cannot stall the scan. */
    private const MAX_PATTERN_BYTES = 16384;

    /** Values whose shape gives them away as a secret, whatever the key is called. */
    private const KNOWN_SECRETS = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',                                      // PEM private key (anchored by its literal prefix)
        '/(?<![A-Za-z0-9])(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{16,}+/',                // Stripe secret / restricted
        '/(?<![A-Za-z0-9])whsec_[A-Za-z0-9]{20,}+/',                                  // Stripe webhook secret
        '/(?<![A-Za-z0-9])gh[pousr]_[A-Za-z0-9]{36,}+/',                              // GitHub token
        '/(?<![A-Za-z0-9])github_pat_[A-Za-z0-9_]{22,}+/',                            // GitHub fine-grained token
        '/(?<![A-Za-z0-9])glpat-[A-Za-z0-9_-]{20,}+/',                                // GitLab token
        '/(?<![A-Za-z0-9])(?:AKIA|ASIA)[0-9A-Z]{16}(?![0-9A-Z])/',                   // AWS access key id
        '/(?<![A-Za-z0-9])xox[abposre]-[A-Za-z0-9-]{10,}+/',                          // Slack token
        '/(?<![A-Za-z0-9])xapp-[A-Za-z0-9-]{20,}+/',                                  // Slack app token
        '#https://hooks\.slack\.com/services/T[A-Z0-9]++/B[A-Z0-9]++/[A-Za-z0-9]++#', // Slack webhook
        '/(?<![A-Za-z0-9])AIza[0-9A-Za-z_-]{35}/',                                   // Google API key
        '/(?<![A-Za-z0-9])sk-(?:proj-|ant-[a-z0-9]++-)?[A-Za-z0-9_-]{32,}+/',         // OpenAI / Anthropic
        '/(?<![A-Za-z0-9])SG\.[A-Za-z0-9_-]{16,}+\.[A-Za-z0-9_-]{16,}+/',            // SendGrid
        '/(?<![A-Za-z0-9])eyJ[A-Za-z0-9_-]{8,}+\.eyJ[A-Za-z0-9_-]{8,}+\.[A-Za-z0-9_-]{8,}+/', // JWT
        '/(?:^|;)\s*+(?:Password|Pwd|AccountKey|SharedAccessKey)\s*+=\s*+[^;\s]++/i', // ADO / Azure connection string
    ];

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $patterns
     * @param  list<string>  $except
     */
    public function __construct(
        private readonly array $keys,
        private readonly array $patterns,
        private readonly array $except,
        private readonly bool $detectValues = true,
    ) {}

    /**
     * A key is sensitive by name (listed in keys, or matching patterns and not except) or, when the
     * value is known, because the value is a connection string with credentials or in a known secret
     * format (the name exceptions do not apply to those checks).
     */
    public function isSensitive(string $key, ?string $value = null): bool
    {
        if ($value !== null && $this->isSecretValue($value)) {
            return true;
        }

        // A name the user listed on purpose wins over a broad exception such as *_PUBLIC_KEY.
        if (Glob::matchesAny($this->keys, $key)) {
            return true;
        }

        return ! Glob::matchesAny($this->except, $key) && Glob::matchesAny($this->patterns, $key);
    }

    /**
     * True when a value is clearly not a real secret: filler (see isFiller()), or a value containing a
     * filler word such as `your-api-key`. A real password containing one of these words also counts,
     * which is the price of not failing builds on example files' filler values. A value in a known secret
     * format is judged by the narrower words only, so `ghp_abcdef...` stays a secret but `AKIA...EXAMPLE`
     * does not.
     */
    public function isPlaceholder(string $value): bool
    {
        if ($this->isFiller($value)) {
            return true;
        }

        $lower = strtolower(trim($value));

        foreach ($this->isSecretValue($value) ? self::KNOWN_SECRET_FILLER_WORDS : self::PLACEHOLDER_WORDS as $word) {
            if (str_contains($lower, $word)) {
                return true;
            }
        }

        return false;
    }

    /** True when the value alone gives it away: a connection string with credentials, or a known secret format. */
    public function isSecretValue(string $value): bool
    {
        return (strlen($value) <= self::MAX_PATTERN_BYTES && preg_match(self::CREDENTIAL_URL, $value) === 1) || $this->isKnownSecret($value);
    }

    /** True when `except` exempts the key by name (a name listed in `keys` is never exempt). */
    public function isExcepted(string $key): bool
    {
        return ! Glob::matchesAny($this->keys, $key) && Glob::matchesAny($this->except, $key);
    }

    /**
     * The narrow form of isPlaceholder(): a whole-value keyword (`null`, `password`, `sail`), a number of up
     * to 6 digits (`8`, `604800`: settings, not secrets), filler such as `<token>` or `xxxx`, or a `${VAR}`
     * reference or `{token}`. A connection string is judged by its password alone, so
     * `postgres://postgres:postgres@db` is filler and `postgres://app:real@${DB_HOST}` is not. A value in a
     * known secret format is never filler for its `${`/`{...}` shape. A value that merely contains a filler
     * word does not count, so `your-api-key` is not filler here.
     */
    public function isFiller(string $value): bool
    {
        $lower = strtolower(trim($value));

        if (in_array($lower, [...self::PLACEHOLDERS, ...self::PLACEHOLDER_WORDS], true) || preg_match('/^\d{1,6}$/', $lower) === 1) {
            return true;
        }

        if (preg_match('/^(?:<.*>|[.*\-_]{3,})$/s', $lower) === 1 || str_contains($lower, 'xxx')) {
            return true;
        }

        $credential = $this->credential($value);

        if ($credential !== null) {
            return $this->isFiller($credential);
        }

        if ($this->isKnownSecret($value)) {
            return false;
        }

        return str_contains($value, '${') || preg_match('/^\{.*\}$/s', $lower) === 1;
    }

    /** The password of a credential URL, or the secret of a connection string; null when there is none. */
    private function credential(string $value): ?string
    {
        if (strlen($value) > self::MAX_PATTERN_BYTES) {
            return null;
        }

        if (preg_match(self::CREDENTIAL_URL, $value, $match) === 1
            || ($this->detectValues && preg_match(self::CREDENTIAL_PAIR, $value, $match) === 1 && trim($match[1]) !== '')) {
            return trim($match[1]);
        }

        return null;
    }

    /** True when the value has the shape of a well-known secret (envlens.sensitive.detect_values). */
    public function isKnownSecret(string $value): bool
    {
        if (! $this->detectValues) {
            return false;
        }

        if (strlen($value) > self::MAX_PATTERN_BYTES) {
            return str_contains($value, '-----BEGIN ') && str_contains($value, 'PRIVATE KEY-----');
        }

        foreach (self::KNOWN_SECRETS as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Empty: `(empty)`. Up to 4 characters: `••••` (a prefix would give away most of it).
     * Longer: the first 2 characters + `••••`.
     */
    public function mask(?string $value): string
    {
        if ($value === null || $value === '') {
            return '(empty)';
        }

        if (mb_strlen($value) <= 4) {
            return '••••';
        }

        return mb_substr($value, 0, 2).'••••';
    }
}
