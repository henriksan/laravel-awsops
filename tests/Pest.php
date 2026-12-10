<?php

declare(strict_types=1);

use LaravelAwsOps\Secrets\SensitiveKeys;
use LaravelAwsOps\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

const SECRET = 's3cr3t-VALUE_123';

/** The classifier with the shipped patterns (config/ops.php). */
function shippedSensitiveKeys(): SensitiveKeys
{
    $config = require dirname(__DIR__).'/config/ops.php';

    return new SensitiveKeys(array_map('strtoupper', $config['secrets']['sensitive_patterns']));
}

/**
 * Reads an Insights double-quoted literal from the start of $source the way
 * Insights does (backslash escapes the next character).
 *
 * @return array{0: string, 1: int} the value and how many characters the literal used
 */
function readInsightsLiteral(string $source): array
{
    expect($source[0])->toBe('"');

    $value = '';

    for ($index = 1, $length = strlen($source); $index < $length; $index++) {
        $character = $source[$index];

        if ($character === '\\') {
            $value .= $source[++$index] ?? '';

            continue;
        }

        if ($character === '"') {
            return [$value, $index + 1];
        }

        $value .= $character;
    }

    throw new RuntimeException('Unterminated literal');
}
