<?php

declare(strict_types=1);

use LaravelAwsOps\Agent\SecretScrubber;

$scrub = static fn (string $text): string => SecretScrubber::fromEnvironment()->scrubText($text);

$withPattern = static function (string $pattern): void {
    config()->set('ops.secrets.sensitive_patterns', [...config('ops.secrets.sensitive_patterns'), $pattern]);
};

it('masks a value under a sensitive config key wherever it appears bare', function () use ($scrub): void {
    config()->set('services.acme.secret', 'zebra-crossing-77');

    expect($scrub('x zebra-crossing-77 y zebra-crossing-77'))->toBe('x [redacted] y [redacted]');
});

it('honours custom sensitive patterns', function () use ($scrub, $withPattern): void {
    config()->set('services.acme.banana_code', 'yellow-curve-4242');

    expect($scrub('yellow-curve-4242'))->toBe('yellow-curve-4242');

    $withPattern('BANANA');

    expect($scrub('yellow-curve-4242'))->toBe('[redacted]');
});

it('masks environment values by name, custom patterns included', function () use ($scrub, $withPattern): void {
    $this->setOpsEnv('ACME_API_TOKEN', 'tok-ABCDEF123456');
    $this->setOpsEnv('ACME_BANANA_CODE', 'banana-env-98765');

    expect($scrub('a tok-ABCDEF123456 b'))->toBe('a [redacted] b')
        ->and($scrub('banana-env-98765'))->toBe('banana-env-98765');

    $withPattern('BANANA');

    expect($scrub('banana-env-98765'))->toBe('[redacted]');
});

it('masks credential URLs and their passwords', function () use ($scrub): void {
    config()->set('database.connections.pg.url', 'postgres://app:pa55-w0rd-xyz@db.internal/app');

    expect($scrub('dsn postgres://app:pa55-w0rd-xyz@db.internal/app'))->toBe('dsn [redacted]')
        ->and($scrub('password was pa55-w0rd-xyz'))->toBe('password was [redacted]');
});

it('masks the app key with and without its prefix', function () use ($scrub): void {
    $key = (string) config('app.key');
    $previous = 'base64:'.base64_encode(str_repeat('p', 32));
    config()->set('app.previous_keys', [$previous]);

    expect($key)->toStartWith('base64:')
        ->and($scrub($key))->toBe('[redacted]')
        ->and($scrub('k='.substr($key, 7)))->toBe('k=[redacted]')
        ->and($scrub($previous))->toBe('[redacted]')
        ->and($scrub('k='.substr($previous, 7)))->toBe('k=[redacted]');
});

it('ignores identifiers and the pattern list itself', function () use ($scrub): void {
    config()->set('services.google.client_id', 'client-id-123456');

    expect($scrub('client-id-123456'))->toBe('client-id-123456')
        ->and($scrub('PASSWORD CREDENTIAL SIGNATURE'))->toBe('PASSWORD CREDENTIAL SIGNATURE');
});

it('keeps the documented length boundary', function () use ($scrub): void {
    config()->set('services.acme.secret', 'abc123');
    config()->set('services.other.password', 'users');

    expect($scrub('abc123 from users'))->toBe('[redacted] from users');
});

it('masks the longest value first', function () use ($scrub): void {
    config()->set('services.acme.secret', 'abcdef12');
    config()->set('services.acme.token', 'abcdef12-longer');

    expect($scrub('abcdef12-longer'))->toBe('[redacted]');
});

it('walks data', function (): void {
    config()->set('services.acme.secret', 'zebra-crossing-77');

    $data = SecretScrubber::fromEnvironment()->scrubData([
        'a' => 'zebra-crossing-77',
        'n' => ['zebra-crossing-77' => 1, 2, true, null],
        'i' => 7,
    ]);

    expect($data)->toBe([
        'a' => '[redacted]',
        'n' => ['[redacted]' => 1, 0 => 2, 1 => true, 2 => null],
        'i' => 7,
    ]);
});

it('survives closures and objects in config', function (): void {
    config()->set('services.acme.token', static fn (): string => 'x');
    config()->set('services.acme.key', new stdClass);

    expect(SecretScrubber::fromEnvironment())->toBeInstanceOf(SecretScrubber::class);
});

it('never exposes its values', function (): void {
    config()->set('services.acme.secret', 'zebra-crossing-77');
    $scrubber = SecretScrubber::fromEnvironment();

    expect(print_r($scrubber, true))->not->toContain('zebra-crossing-77')
        ->and(static fn () => serialize($scrubber))->toThrow(LogicException::class);
});
