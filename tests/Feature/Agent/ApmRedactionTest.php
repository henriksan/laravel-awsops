<?php

declare(strict_types=1);

use LaravelAwsOps\Agent\ApmRedaction;
use LaravelAwsOps\Logs\LogRedactor;

// What every APM answer goes through on the agent: configured secret
// values scrubbed, the log rules plus configured header and field names
// masked, text clipped, identifiers kept.

beforeEach(function (): void {
    config([
        'ops.apm.redact' => ['headers' => [], 'fields' => []],
        'ops.apm.limits' => ['text' => 2000, 'stack_trace' => 32768, 'response_bytes' => 1048576],
        'nightwatch' => [],
        'nightowl' => [],
    ]);
});

/** A timeline event whose label is $label. */
$event = static fn (string $label): array => ['events' => [['offset_ms' => 1.0, 'type' => 'log', 'label' => $label, 'detail' => null, 'duration_ms' => null, 'level' => 'info']]];

it('masks configured headers', function () use ($event): void {
    $data = $event('X-Shop-Key: '.SECRET);

    $without = ApmRedaction::fromConfig()->apply($data);
    config(['ops.apm.redact.headers' => ['X-Shop-Key']]);
    $with = ApmRedaction::fromConfig()->apply($data);

    expect($with['events'][0]['label'])->not->toContain(SECRET)->toContain(LogRedactor::Mask)
        ->and($without['events'][0]['label'])->toContain(SECRET);
});

it("takes Nightwatch's redact_headers as a list and as a comma string", function (mixed $headers) use ($event): void {
    config(['nightwatch.redact_headers' => $headers]);

    $data = ApmRedaction::fromConfig()->apply($event('X-Game-Pass: '.SECRET));

    expect(ApmRedaction::headers())->toContain('X-Game-Pass')
        ->and($data['events'][0]['label'])->not->toContain(SECRET);
})->with([
    'list' => [['Authorization', 'X-Game-Pass']],
    'comma string' => ['Authorization,X-Game-Pass'],
]);

it('masks configured fields in JSON bodies inside log and exception messages', function (): void {
    config([
        'ops.apm.redact.fields' => ['shop_pin'],
        'nightwatch.redact_payload_fields' => ['wallet_pin'],
        'nightowl.capture.redact_response_fields' => 'session_secret,card_cvv',
    ]);

    $data = ApmRedaction::fromConfig()->apply([
        'events' => [
            ['type' => 'log', 'label' => 'checkout {"shop_pin":"'.SECRET.'","wallet_pin":"'.SECRET.'"}'],
            ['type' => 'exception', 'label' => 'Declined: {"session_secret":"'.SECRET.'","card_cvv":"'.SECRET.'","amount":"1.00"}'],
        ],
        'issue' => ['message' => 'body {"card_cvv":"'.SECRET.'"}'],
    ]);

    expect(json_encode($data))->not->toContain(SECRET)
        ->and($data['events'][1]['label'])->toContain('"amount":"1.00"');
});

it('masks configured secret values by value', function () use ($event): void {
    config(['database.connections.nightowl' => ['driver' => 'pgsql', 'password' => 'Pg-Passw0rd-Value']]);

    $data = ApmRedaction::fromConfig()->apply($event('select 1 /* Pg-Passw0rd-Value */'));

    expect($data['events'][0]['label'])->not->toContain('Pg-Passw0rd-Value')->toContain(LogRedactor::Mask);
});

it('keeps identifiers verbatim while the same digits in a label are masked', function (): void {
    $trace = '0b5d2b6e-7a43-4d1e-4111-111111111111';
    $hash = 'abcdef4111111111111111abcdefabcd';
    $fingerprint = '4111111111111111';

    $data = ApmRedaction::fromConfig()->apply([
        'recent' => [['trace' => $trace, 'hash' => $hash, 'fingerprint' => $fingerprint, 'label' => 'card 4111111111111111']],
    ]);

    expect($data['recent'][0]['trace'])->toBe($trace)
        ->and($data['recent'][0]['hash'])->toBe($hash)
        ->and($data['recent'][0]['fingerprint'])->toBe($fingerprint)
        ->and($data['recent'][0]['label'])->toBe('card [card]');
});

it("masks an issue activity's free-text from and to, while status values pass unchanged", function (): void {
    config(['ops.apm.redact.headers' => ['X-Shop-Key']]);

    $data = ApmRedaction::fromConfig()->apply(['activity' => [
        ['at' => '2026-11-24 12:40:00', 'who' => 'ops', 'action' => 'assigned', 'from' => 'Bearer '.SECRET, 'to' => 'X-Shop-Key: '.SECRET],
        ['at' => '2026-11-24 12:41:00', 'who' => 'ops', 'action' => 'status_changed', 'from' => 'resolved', 'to' => 'open'],
    ]]);

    expect(ApmRedaction::Verbatim)->not->toContain('from')->not->toContain('to')
        ->and($data['activity'][0]['from'])->not->toContain(SECRET)
        ->and($data['activity'][0]['to'])->not->toContain(SECRET)->toContain(LogRedactor::Mask)
        ->and($data['activity'][1]['from'])->toBe('resolved')
        ->and($data['activity'][1]['to'])->toBe('open');
});

it('clips text to limits.text and a stack trace to limits.stack_trace', function (): void {
    config(['ops.apm.limits.text' => 200, 'ops.apm.limits.stack_trace' => 1024]);
    $redaction = ApmRedaction::fromConfig();

    $data = $redaction->apply([
        'long' => str_repeat('a', 500),
        'exact' => str_repeat('b', 200),
        'stack_trace' => str_repeat('c', 5000),
        'trace_exact' => ['stack_trace' => str_repeat('d', 1024)],
    ]);

    expect(mb_strlen($data['long']))->toBe(200)->and($data['long'])->toEndWith(ApmRedaction::Clipped)
        ->and($data['exact'])->toBe(str_repeat('b', 200))
        ->and(mb_strlen($data['stack_trace']))->toBe(1024)->and($data['stack_trace'])->toEndWith(ApmRedaction::Clipped)
        ->and($data['trace_exact']['stack_trace'])->toBe(str_repeat('d', 1024));
});

it('clamps limits to their ranges and uses the default for a non-number', function (): void {
    config(['ops.apm.limits' => ['text' => 5, 'stack_trace' => 'abc', 'response_bytes' => 10]]);
    $redaction = ApmRedaction::fromConfig();

    expect($redaction->textLimit)->toBe(200)
        ->and($redaction->stackTraceLimit)->toBe(32768)
        ->and($redaction->responseBytes)->toBe(65536);

    config(['ops.apm.limits' => ['text' => 'abc', 'stack_trace' => '999999999', 'response_bytes' => '70000']]);
    $redaction = ApmRedaction::fromConfig();

    expect($redaction->textLimit)->toBe(2000)
        ->and($redaction->stackTraceLimit)->toBe(262144)
        ->and($redaction->responseBytes)->toBe(70000);
});

it('replaces invalid UTF-8 so the answer encodes', function () use ($event): void {
    $redaction = ApmRedaction::fromConfig();

    $data = $redaction->apply($event("broken \xff\xfe bytes"));

    expect(fn () => json_encode($data, JSON_THROW_ON_ERROR))->not->toThrow(JsonException::class)
        ->and($redaction->encodedSize($data))->toBeGreaterThan(0);
});
