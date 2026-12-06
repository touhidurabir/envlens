<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console\Concerns;

use Touhidurabir\EnvLens\Validation\RulePlan;
use Touhidurabir\EnvLens\Validation\RuleSet;

/** The rules env:validate runs (rules file, environment rules, inferred checks), shared with env:set. */
trait BuildsRulePlans
{
    /**
     * @param  array<string, mixed>  $values
     */
    protected function rulePlan(RuleSet $set, ?string $rulesName, array $values): RulePlan
    {
        return RulePlan::build(
            $set,
            $rulesName,
            $this->environmentFor($values),
            $set->infer ? $this->lens()->inferrer()->infer($this->index(), $this->exampleFile()) : null,
            $this->lens()->sensitivity(),
            $values,
        );
    }

    /**
     * The file's own APP_ENV, so validating .env.production on a laptop still applies production's rules.
     * An --environment option, where the command has one, wins.
     *
     * @param  array<string, mixed>  $values
     */
    protected function environmentFor(array $values): string
    {
        $fromValues = $values['APP_ENV'] ?? null;
        $default = is_string($fromValues) && $fromValues !== '' ? $fromValues : (string) $this->laravel->environment();

        return $this->input->hasOption('environment') ? $this->stringOption('environment', $default) : $default;
    }
}
