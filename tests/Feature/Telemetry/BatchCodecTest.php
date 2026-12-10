<?php

declare(strict_types=1);

use LaravelAwsOps\Telemetry\BatchCodec;

it('round-trips a batch', function (): void {
    $records = [
        ['t' => 'request', 'url' => 'https://example.com/a/b?c=d', 'duration' => 1.0, 'name' => 'Grüße, 世界 🚀'],
        ['t' => 'query', 'sql' => 'select 1', 'nested' => ['a' => [1, 2, ['b' => null]], 'ok' => true]],
    ];

    $decoded = BatchCodec::decode(BatchCodec::encode($records));

    expect($decoded)->toBe($records)
        ->and($decoded[0]['duration'])->toBeFloat();
});

it('is JSON-safe in a queue payload', function (): void {
    $records = [['t' => 'request', 'text' => str_repeat('telemetry ', 50)]];
    $encoded = BatchCodec::encode($records);

    expect($encoded)->toMatch('/^[A-Za-z0-9+\/=]+$/')
        ->and(json_encode(['data' => $encoded], JSON_THROW_ON_ERROR))->toBeString()
        ->and(fn () => json_encode(['data' => gzencode((string) json_encode($records))], JSON_THROW_ON_ERROR))
        ->toThrow(JsonException::class);
});

it('resolves JsonSerializable values at encode time', function (): void {
    $lazy = new class implements JsonSerializable
    {
        public function jsonSerialize(): string
        {
            return 'resolved';
        }
    };

    expect(BatchCodec::decode(BatchCodec::encode([['t' => 'log', 'value' => $lazy]])))
        ->toBe([['t' => 'log', 'value' => 'resolved']]);
});

it('substitutes invalid UTF-8 instead of throwing', function (): void {
    $decoded = BatchCodec::decode(BatchCodec::encode([['t' => 'log', 'message' => "\xB1\x31"]]));

    expect($decoded)->toBeArray()->toHaveCount(1)
        ->and($decoded[0]['message'])->toBe("\u{FFFD}1");
});

it('rejects malformed payloads', function (string $payload): void {
    expect(BatchCodec::decode($payload))->toBeNull();
})->with([
    'not base64' => '###not-base64###',
    'plain text' => base64_encode('plain text'),
    'gzip of not json' => base64_encode((string) gzencode('not json')),
    'gzip of a string' => base64_encode((string) gzencode('"a string"')),
    'gzip of a list of scalars' => base64_encode((string) gzencode('[1, 2]')),
]);

it("refuses a gzip bomb through the fork's guard", function (): void {
    // The guard inflates up to its 200 MB limit before refusing.
    $limit = (string) ini_get('memory_limit');
    if ($limit !== '-1') {
        ini_set('memory_limit', '1G');
    }

    $deflate = deflate_init(ZLIB_ENCODING_GZIP);
    $chunk = str_repeat("\0", 1024 * 1024);
    $gzip = '';

    for ($i = 0; $i < 210; $i++) {
        $gzip .= deflate_add($deflate, $chunk, ZLIB_NO_FLUSH);
    }
    $gzip .= deflate_add($deflate, '', ZLIB_FINISH);
    unset($chunk);

    expect(strlen($gzip))->toBeLessThan(1024 * 1024)
        ->and(BatchCodec::decode(base64_encode($gzip)))->toBeNull();

    ini_set('memory_limit', $limit);
});

it('round-trips an empty batch', function (): void {
    expect(BatchCodec::decode(BatchCodec::encode([])))->toBe([]);
});
