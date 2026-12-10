<?php

declare(strict_types=1);

use LaravelAwsOps\Logs\LogRedactor;

it('masks every redacted RHO header as a header line', function (string $header): void {
    $redacted = (new LogRedactor)->redact("{$header}: ".SECRET);

    expect($redacted)->not->toContain(SECRET)->toContain(LogRedactor::Mask);
})->with(LogRedactor::Headers);

it('masks every redacted RHO header in a JSON header dump', function (string $header): void {
    $line = '[2026-11-24 10:00:00] production.WARNING: request {"headers":{"'.strtolower($header).'":["'.SECRET.'"],"accept":["application/json"]}}';

    $redacted = (new LogRedactor)->redact($line);

    expect($redacted)->not->toContain(SECRET)->toContain('"accept":["application/json"]');
})->with(LogRedactor::Headers);

it('masks secret fields in every shape they are logged', function (string $line): void {
    $redacted = (new LogRedactor)->redact($line);

    expect($redacted)->not->toContain(SECRET)->not->toContain('abc.def');
})->with([
    'JSON token' => '[2026-11-24 10:00:00] production.DEBUG: Wallet resolved from token {"token":"'.SECRET.'","game_id":"dd"}',
    'JSON player_token' => '{"player_token": "'.SECRET.'"}',
    'JSON password' => '{"password":"'.SECRET.'"}',
    'JSON pass_key' => '{"pass_key":"'.SECRET.'"}',
    'JSON api_key' => '{"api_key":"'.SECRET.'"}',
    'JSON number value' => '{"token":'.'98765432'.SECRET.'}',
    'JSON with escaped quote in value' => '{"password":"ab\"c'.SECRET.'"}',
    'escaped JSON in a JSON string' => '{"body":"{\"token\":\"'.SECRET.'\",\"amount\":\"1.00\"}"}',
    'query string' => 'GET /api/rho/launch?game=dd&token='.SECRET.'&lang=en',
    'form body' => 'password='.SECRET.'&remember=1',
    'PHP array' => "array ( 'token' => '".SECRET."', )",
    'print_r' => 'Array ( [pass_key] => '.SECRET.' )',
    'bearer anywhere' => 'calling wallet with Bearer '.SECRET,
    'JWT' => 'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.'.SECRET,
    'session token header lower case' => 'session-token: '.SECRET,
    'header name with underscores' => '{"game_launch_pass_key":"'.SECRET.'"}',
]);

it('masks AWS access key ids', function (): void {
    expect((new LogRedactor)->redact('key AKIAIOSFODNN7EXAMPLE used'))->toBe('key '.LogRedactor::Mask.' used');
});

it('masks GitHub tokens anywhere in a line', function (string $token): void {
    expect((new LogRedactor)->redact("dispatch failed with {$token} (401)"))->toBe('dispatch failed with [redacted] (401)')
        ->and((new LogRedactor)->redact('{"github_token":"'.$token.'"}'))->not->toContain($token);
})->with([
    // Split after the prefix so the source holds no token-shaped literal (the public-tree check).
    'fine-grained' => 'github_pat_'.'11ABCDEFG0123456789_abcdefghijklmnopqrstuvwxyzABCDEFGHIJ',
    'classic' => 'ghp_'.'abcdefghijklmnopqrstuvwxyz0123456789',
]);

it('masks card numbers that pass the Luhn check', function (string $card): void {
    expect((new LogRedactor)->redact("card {$card} declined"))->toBe('card [card] declined');
})->with([
    '4111111111111111',
    '4111 1111 1111 1111',
    '5500-0000-0000-0004',
    '378282246310005',
]);

it('leaves ordinary lines alone', function (string $line): void {
    expect((new LogRedactor)->redact($line))->toBe($line);
})->with([
    'plain' => '[2026-11-24 10:00:00] production.INFO: Round 8812734 settled {"game_id":"dd","amount":"1.50"}',
    'the word token in a message' => 'Wallet adapter failed for token {"adapter":"acme","error":"timeout"}',
    'epoch milliseconds' => 'took 1732443600123 ms since epoch',
    'a long id that fails Luhn' => 'round 4111111111111112',
    'queue line' => '2026-11-24 10:00:00 App\Jobs\SettleRound ............ RUNNING',
]);

it('masks values sent to the Secrets page and SecretStrings', function (string $line): void {
    $redacted = (new LogRedactor)->redact($line);

    expect($redacted)->not->toContain(SECRET)->toContain(LogRedactor::Mask);
})->with([
    'livewire call' => '{"calls":[{"path":"","method":"saveValue","params":["'.SECRET.'"]}]}',
    'SecretString' => 'PutSecretValue {"SecretId":"rhoaws/portal","SecretString":"'.SECRET.'"}',
]);

it('masks a header added through the constructor', function (): void {
    $line = 'X-Shop-Key: '.SECRET;

    expect((new LogRedactor(['X-Shop-Key']))->redact($line))->not->toContain(SECRET)->toContain(LogRedactor::Mask)
        ->and((new LogRedactor)->redact($line))->toBe($line);
});

it('masks a field added through the constructor in JSON, a PHP array and a query string', function (string $line): void {
    expect((new LogRedactor([], ['shop_pin']))->redact($line))->not->toContain(SECRET)->toContain(LogRedactor::Mask)
        ->and((new LogRedactor)->redact($line))->toContain(SECRET);
})->with([
    'JSON' => '{"shop_pin":"'.SECRET.'"}',
    'PHP array' => "'shop_pin' => '".SECRET."'",
    'query string' => 'a=1&shop_pin='.SECRET,
]);

it('ignores invalid extra names without error', function (): void {
    $redactor = new LogRedactor([' ', 'a b', str_repeat('x', 65), 'x(y', 42], [' ', 'a b', str_repeat('x', 65), 'x(y', 42]);
    $sample = 'GET /shop?a b=1&x(y=2 '.str_repeat('x', 65).': 3';

    expect($redactor->redact($sample))->toBe((new LogRedactor)->redact($sample))
        ->and($redactor->redact('Authorization: Bearer '.SECRET))->not->toContain(SECRET);
});

it('keeps the built-in rules with extras present', function (string $line): void {
    $redacted = (new LogRedactor(['X-Shop-Key'], ['shop_pin']))->redact($line);

    expect($redacted)->not->toContain(SECRET)->not->toContain('4111 1111 1111 1111')->not->toContain('AKIAIOSFODNN7EXAMPLE');
})->with([
    'bearer' => 'calling wallet with Bearer '.SECRET,
    'JWT' => 'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.'.SECRET,
    'AKIA' => 'key AKIAIOSFODNN7EXAMPLE used',
    'Luhn card' => 'paid with 4111 1111 1111 1111 today',
]);
