<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use InvalidArgumentException;

/**
 * An APM request the agent will not read: an unknown parameter, a value
 * outside its allow-list, a limit above the cap or an oversized query.
 * The message is always a fixed string built from code, never from input.
 */
final class ApmRequestRefused extends InvalidArgumentException {}
