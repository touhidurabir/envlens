<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

/**
 * Whether a person can answer prompts: STDIN is a real terminal. Deliberately independent of the app environment
 * and of SHELL_INTERACTIVE, which a caller controls (`--env=testing`, `APP_ENV=testing`) and which must not
 * unlock production writes. Tests bind `new Terminal(true)` to drive prompts.
 */
final class Terminal
{
    public function __construct(private readonly ?bool $attached = null) {}

    public function attached(): bool
    {
        return $this->attached ?? (defined('STDIN') && stream_isatty(STDIN));
    }
}
