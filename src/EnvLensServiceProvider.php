<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use Touhidurabir\EnvLens\Analysis\EnvAnalyzer;
use Touhidurabir\EnvLens\Console\AuditCommand;
use Touhidurabir\EnvLens\Console\CleanupCommand;
use Touhidurabir\EnvLens\Console\CompareCommand;
use Touhidurabir\EnvLens\Console\ExplainCommand;
use Touhidurabir\EnvLens\Console\GenerateCommand;
use Touhidurabir\EnvLens\Console\KeysCommand;
use Touhidurabir\EnvLens\Console\SetCommand;
use Touhidurabir\EnvLens\Console\SkillCommand;
use Touhidurabir\EnvLens\Console\SyncCommand;
use Touhidurabir\EnvLens\Console\ValidateCommand;
use Touhidurabir\EnvLens\Env\EnvWriter;
use Touhidurabir\EnvLens\Mutation\EnvGenerator;
use Touhidurabir\EnvLens\Mutation\EnvSynchronizer;
use Touhidurabir\EnvLens\Scanning\CodeScanner;
use Touhidurabir\EnvLens\Scanning\ConfigScanner;
use Touhidurabir\EnvLens\Scanning\UsageScanner;
use Touhidurabir\EnvLens\Security\SensitivityDetector;
use Touhidurabir\EnvLens\Support\ProductionGuard;
use Touhidurabir\EnvLens\Validation\EnvValidator;
use Touhidurabir\EnvLens\Validation\RuleInferrer;

class EnvLensServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/envlens.php', 'envlens');

        $this->app->singleton(ConfigScanner::class);
        $this->app->singleton(CodeScanner::class);
        $this->app->singleton(UsageScanner::class, fn (Application $app): UsageScanner => new UsageScanner(
            $app->make(ConfigScanner::class),
            $app->make(CodeScanner::class),
            (array) config('envlens.scan'),
        ));
        $this->app->singleton(SensitivityDetector::class, fn (): SensitivityDetector => new SensitivityDetector(
            $this->stringList('envlens.sensitive.keys'),
            $this->stringList('envlens.sensitive.patterns'),
            $this->stringList('envlens.sensitive.except'),
            (bool) config('envlens.sensitive.detect_values', true),
        ));
        $this->app->singleton(EnvWriter::class, fn (Application $app): EnvWriter => new EnvWriter(
            $app->make(Filesystem::class),
            (array) config('envlens.write'),
        ));
        $this->app->singleton(ProductionGuard::class, fn (Application $app): ProductionGuard => new ProductionGuard(
            $app,
            $this->stringList('envlens.production_environments'),
            (string) config('envlens.files.source', '.env'),
        ));
        $this->app->singleton(EnvAnalyzer::class, fn (Application $app): EnvAnalyzer => new EnvAnalyzer(
            $app->make(SensitivityDetector::class),
            $this->stringList('envlens.cleanup.keep'),
            $this->stringList('envlens.scan.allow_env_outside_config'),
            $this->stringList('envlens.required'),
            $this->stringList('envlens.optional'),
            $this->stringList('envlens.ci.allow_values'),
            // A config published before 1.2 has no `frontend` key (the merge is shallow): keep the check on.
            $this->stringList('envlens.sensitive.frontend', ['VITE_*', 'MIX_*']),
        ));
        $this->app->singleton(EnvGenerator::class, fn (Application $app): EnvGenerator => new EnvGenerator(
            $app->make(SensitivityDetector::class),
            $this->stringList('envlens.generate.skip_defaults'),
        ));
        $this->app->singleton(EnvSynchronizer::class, fn (Application $app): EnvSynchronizer => new EnvSynchronizer(
            $app->make(SensitivityDetector::class),
            $this->stringList('envlens.cleanup.keep'),
            $this->stringList('envlens.generate.skip_defaults'),
        ));
        $this->app->singleton(EnvValidator::class, fn (Application $app): EnvValidator => new EnvValidator(
            $app->make(SensitivityDetector::class),
            $app->make(Factory::class),
        ));
        $this->app->singleton(RuleInferrer::class, fn (Application $app): RuleInferrer => new RuleInferrer(
            $app->make(EnvAnalyzer::class),
            $app->make(SensitivityDetector::class),
        ));
        $this->app->singleton(EnvLens::class, fn (Application $app): EnvLens => new EnvLens(
            $app->make(UsageScanner::class),
            $app->make(SensitivityDetector::class),
            $app->make(EnvWriter::class),
            $app->make(ProductionGuard::class),
            $app->make(EnvAnalyzer::class),
            $app->make(EnvGenerator::class),
            $app->make(EnvSynchronizer::class),
            $app->make(EnvValidator::class),
            $app->make(RuleInferrer::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([KeysCommand::class, CompareCommand::class, AuditCommand::class, ExplainCommand::class, GenerateCommand::class, SyncCommand::class, CleanupCommand::class, ValidateCommand::class, SetCommand::class, SkillCommand::class]);

            $this->publishes([
                __DIR__.'/../config/envlens.php' => config_path('envlens.php'),
            ], 'envlens-config');
        }
    }

    /**
     * @param  list<string>  $default  used when the key is absent
     * @return list<string>
     */
    private function stringList(string $key, array $default = []): array
    {
        return array_values(array_map(strval(...), (array) config($key, $default)));
    }
}
