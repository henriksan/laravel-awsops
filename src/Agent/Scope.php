<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

/**
 * What a console key may do on an agent. A key's granted scopes are capped
 * by the agent's own ops.agent.scopes.
 */
enum Scope: string
{
    case Read = 'read';
    case Apm = 'apm';
    case ActQueues = 'act:queues';
    case ActCache = 'act:cache';
    case ActArtisan = 'act:artisan';
    case ActApm = 'act:apm';

    public function isAct(): bool
    {
        return str_starts_with($this->value, 'act:');
    }

    /**
     * The known scopes among $values, de-duplicated, in enum order. Unknown
     * names and non-strings are dropped; a non-array gives none.
     *
     * @return list<self>
     */
    public static function listFrom(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $wanted = array_filter($values, is_string(...));

        return array_values(array_filter(
            self::cases(),
            static fn (self $scope): bool => in_array($scope->value, $wanted, true),
        ));
    }
}
