<?php

declare(strict_types=1);

namespace LaravelAwsOps\Exceptions;

use InvalidArgumentException;
use LaravelAwsOps\Aws\AwsApps;

final class UnknownAwsApp extends InvalidArgumentException
{
    /**
     * An id that is not a valid app id is not echoed: it may come from a
     * request.
     */
    public static function named(string $id): self
    {
        if (preg_match(AwsApps::IdPattern, $id) === 1) {
            return new self("No AWS configuration for app \"{$id}\" (ops.aws.apps).");
        }

        return new self('No AWS configuration for that app id (ops.aws.apps).');
    }
}
