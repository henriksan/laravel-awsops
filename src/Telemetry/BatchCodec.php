<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use NightOwl\Agent\PayloadParser;

/**
 * A telemetry batch as it travels on the queue: JSON (Nightwatch's own
 * flags, so JsonSerializable values resolve here), gzipped, then base64 so
 * the queue payload stays valid JSON. Decoding reuses the NightOwl writer's
 * PayloadParser for its gzip detection and its decompression-bomb guard;
 * only the queued job decodes, so the class is loaded on a worker only.
 */
final class BatchCodec
{
    /** Stands in for Nightwatch's 7-character token hash in the wire frame. */
    public const string TokenHash = 'opsqueu';

    private const int JsonFlags = JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_THROW_ON_ERROR
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE;

    /**
     * @param  array<int, mixed>  $records
     *
     * @throws \JsonException
     */
    public static function encode(array $records): string
    {
        return base64_encode((string) gzencode(json_encode($records, self::JsonFlags)));
    }

    /**
     * @return list<array<string, mixed>>|null null when the payload is not a batch
     */
    public static function decode(string $payload): ?array
    {
        $gzip = base64_decode($payload, true);

        if ($gzip === false) {
            return null;
        }

        $body = 'v1:'.self::TokenHash.':'.$gzip;
        $raw = strlen($body).':'.$body;

        $parsed = (new PayloadParser(true))->parse($raw);

        if ($parsed === null || $parsed['type'] !== 'json') {
            return null;
        }

        $records = $parsed['records'] ?? null;

        if (! is_array($records) || ! array_is_list($records)) {
            return null;
        }

        foreach ($records as $record) {
            if (! is_array($record)) {
                return null;
            }
        }

        /** @var list<array<string, mixed>> $records */
        return $records;
    }
}
