<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Exceptions\EnvFileNotFound;
use Touhidurabir\EnvLens\Exceptions\ProductionGuardException;
use Touhidurabir\EnvLens\Scanning\UsageScanner;

final class ProductionGuard
{
    /**
     * @param  list<string>  $environments
     */
    public function __construct(
        private readonly Application $app,
        private readonly array $environments,
        private readonly string $sourceFile = '.env',
    ) {}

    /** By the running app's environment, or APP_ENV in the env file of the running app or of $basePath. */
    public function isProduction(string $basePath): bool
    {
        // environment() with no arguments returns the name, which is always truthy.
        if ($this->environments === []) {
            return false;
        }

        if ($this->app->environment(...$this->environments)) {
            return true;
        }

        // --env changes what environment() says, and --path moves $basePath; neither moves the running app.
        return $this->isListed($this->app->make('config')->get('app.env'))
            || $this->fileSaysProduction($this->app->basePath())
            || $this->fileSaysProduction($basePath);
    }

    private function fileSaysProduction(string $basePath): bool
    {
        return $this->isProductionFile(UsageScanner::isAbsolute($this->sourceFile) ? $this->sourceFile : rtrim($basePath, '/\\').'/'.$this->sourceFile);
    }

    /** Whether APP_ENV in this env file is a production environment. */
    public function isProductionFile(string $file): bool
    {
        if ($this->environments === []) {
            return false;
        }

        try {
            return $this->isListed(EnvFile::fromPath($file)->get('APP_ENV'));
        } catch (EnvFileNotFound) {
            // A file that is there but can't be read is often a production one, owned by another user.
            return @is_file($file);
        }
    }

    /** With patterns such as `prod*`, as environment() takes them. */
    private function isListed(mixed $environment): bool
    {
        return is_string($environment) && Str::is($this->environments, $environment);
    }

    public function ensureAllowed(string $basePath, string $what): void
    {
        if ($this->isProduction($basePath)) {
            throw ProductionGuardException::refusing($what);
        }
    }
}
