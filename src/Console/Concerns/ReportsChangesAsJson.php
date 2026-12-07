<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console\Concerns;

use Touhidurabir\EnvLens\Mutation\Change;
use Touhidurabir\EnvLens\Mutation\ChangeReason;

/** The `changes` list of the write commands' --json output. A secret's value is never included. */
trait ReportsChangesAsJson
{
    /**
     * @param  list<Change>  $changes
     * @return list<array{key: string, action: string, reason: ?string, value: ?string, sensitive: bool}>
     */
    protected function changesJson(array $changes, ?string $reason = null): array
    {
        return array_map(function (Change $change) use ($reason): array {
            $sensitive = $change->reason === ChangeReason::Secret || $this->lens()->sensitivity()->isSensitive($change->key, $change->value);

            return [
                'key' => $change->key,
                'action' => $change->type->value,
                'reason' => $reason ?? $change->reason?->value,
                'value' => $sensitive ? null : $change->value,
                'sensitive' => $sensitive,
            ];
        }, $changes);
    }
}
