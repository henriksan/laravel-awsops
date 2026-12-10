<?php

declare(strict_types=1);

use LaravelAwsOps\Secrets\SensitiveKeys;

it('reads the shipped patterns from ops.secrets', function (): void {
    expect(SensitiveKeys::fromConfig()->patterns)->toBe([
        'SECRET', 'PASSWORD', 'PASS', 'PWD', 'TOKEN', 'KEY', 'PRIVATE', 'CREDENTIAL',
        'AUTH', 'SALT', 'SIGNATURE', 'DSN', 'WEBHOOK',
    ]);
});

it('upper-cases, trims and drops empty configured patterns', function (): void {
    config(['ops.secrets.sensitive_patterns' => [' secret ', '', 'token']]);

    $keys = SensitiveKeys::fromConfig();

    expect($keys->patterns)->toBe(['SECRET', 'TOKEN'])
        ->and($keys->isSensitiveKey('MY_TOKEN'))->toBeTrue()
        ->and($keys->isSensitiveKey('DB_PASSWORD'))->toBeFalse();
});

it('masks nothing by name without patterns, but still masks a credential URL', function (): void {
    config(['ops.secrets.sensitive_patterns' => []]);

    $keys = SensitiveKeys::fromConfig();

    expect($keys->isSensitive('DB_PASSWORD', 'x'))->toBeFalse()
        ->and($keys->isSensitive('DATABASE_URL', 'postgres://u:p@h/db'))->toBeTrue();
});
