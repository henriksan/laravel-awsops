<?php

declare(strict_types=1);

namespace LaravelAwsOps\Redis;

use LogicException;

/**
 * A command or argument ReadOnlyRedis refuses: a programming error, never a
 * read failure.
 */
final class ReadOnlyViolation extends LogicException {}
