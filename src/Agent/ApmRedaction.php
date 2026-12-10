<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Illuminate\Http\JsonResponse;
use LaravelAwsOps\Logs\LogRedactor;

/**
 * What every APM answer goes through before it leaves the app: each string
 * is scrubbed of configured secret values, masked by the log redaction
 * rules (plus the header and field names in ops.apm.redact, Nightwatch's
 * redact_headers and redact_payload_fields and NightOwl's
 * capture.redact_response_fields) and clipped to ops.apm.limits.text
 * (a stack trace to limits.stack_trace). Identifier fields (Verbatim) are
 * clipped but never pattern-masked, so a mask cannot break a link. Keys
 * and non-string values are kept.
 */
final readonly class ApmRedaction
{
    /** Keys whose string values are identifiers, enums or timestamps. */
    public const array Verbatim = ['hash', 'trace', 'fingerprint', 'at', 'first_seen', 'last_seen', 'status', 'type', 'subtype', 'method', 'level', 'action'];

    public const string Clipped = '…';

    /** Deeper subtrees are dropped; no APM read nests this deep. */
    public const int MaxDepth = 16;

    /** @var array<string, array{0: int, 1: int, 2: int}> default, min, max */
    private const array Limits = [
        'text' => [2_000, 200, 20_000],
        'stack_trace' => [32_768, 1_024, 262_144],
        'response_bytes' => [1_048_576, 65_536, 8_388_608],
    ];

    public function __construct(
        private LogRedactor $redactor,
        private SecretScrubber $scrubber,
        public int $textLimit,
        public int $stackTraceLimit,
        public int $responseBytes,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            new LogRedactor(self::headers(), self::fields()),
            SecretScrubber::fromEnvironment(),
            self::limit('text'),
            self::limit('stack_trace'),
            self::limit('response_bytes'),
        );
    }

    /**
     * The extra header names: ops.apm.redact.headers and Nightwatch's
     * redact_headers.
     *
     * @return list<string>
     */
    public static function headers(): array
    {
        return array_values(array_unique([
            ...self::names(config('ops.apm.redact.headers')),
            ...self::names(config('nightwatch.redact_headers')),
        ]));
    }

    /**
     * The extra field names: ops.apm.redact.fields, Nightwatch's
     * redact_payload_fields and NightOwl's capture.redact_response_fields.
     *
     * @return list<string>
     */
    public static function fields(): array
    {
        return array_values(array_unique([
            ...self::names(config('ops.apm.redact.fields')),
            ...self::names(config('nightwatch.redact_payload_fields')),
            ...self::names(config('nightowl.capture.redact_response_fields')),
        ]));
    }

    public function text(string $value, bool $verbatim = false, bool $stackTrace = false): string
    {
        $value = $this->scrubber->scrubText((string) mb_scrub($value, 'UTF-8'));

        if (! $verbatim) {
            $value = $this->redactor->redact($value);
        }

        $limit = $stackTrace ? $this->stackTraceLimit : $this->textLimit;

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1).self::Clipped : $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function apply(array $data): array
    {
        return $this->walk($data, null, 0);
    }

    /**
     * The answer's size as the agent sends it.
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws \JsonException
     */
    public function encodedSize(array $data): int
    {
        return strlen((string) json_encode($data, JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_THROW_ON_ERROR));
    }

    public function tooLarge(): string
    {
        return 'This answer is larger than '.intdiv($this->responseBytes, 1024).' KiB (ops.apm.limits.response_bytes on the app); choose a shorter range or a lower limit.';
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function walk(array $data, ?string $nearest, int $depth): array
    {
        if ($depth >= self::MaxDepth) {
            return [];
        }

        $clean = [];

        foreach ($data as $key => $value) {
            $name = is_string($key) ? $key : $nearest;

            $clean[$key] = match (true) {
                is_array($value) => $this->walk($value, $name, $depth + 1),
                is_string($value) => $this->text($value, in_array($name, self::Verbatim, true), $name === 'stack_trace'),
                default => $value,
            };
        }

        return $clean;
    }

    /** @return list<string> */
    private static function names(mixed $configured): array
    {
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (! is_array($configured)) {
            return [];
        }

        $names = [];

        foreach ($configured as $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[] = trim($name);
            }
        }

        return $names;
    }

    private static function limit(string $name): int
    {
        [$default, $min, $max] = self::Limits[$name];
        $value = config('ops.apm.limits.'.$name);

        if (is_string($value) && preg_match('/\A[0-9]{1,12}\z/', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) ? max($min, min($max, $value)) : $default;
    }
}
