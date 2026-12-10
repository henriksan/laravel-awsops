<?php

declare(strict_types=1);

namespace LaravelAwsOps\Signing;

use InvalidArgumentException;

/**
 * RFC 9421 HTTP message signatures (Ed25519) and RFC 9530 Content-Digest,
 * as this package uses them. Pure functions, no container.
 */
final class HttpMessageSignature
{
    public const string Label = 'ops';

    public const string RequestTag = 'laravel-awsops-request';

    public const string ResponseTag = 'laravel-awsops-response';

    public const string Algorithm = 'ed25519';

    public const int MaxAgeSeconds = 60;

    public const int NonceSeconds = 300;

    public const string OperatorHeader = 'ops-operator';

    public const string OperatorComponent = '"ops-operator"';

    /** The operator's last step-up, "{method}:{unix seconds}", signed by the console. */
    public const string StepUpHeader = 'ops-step-up';

    public const string StepUpComponent = '"ops-step-up"';

    public const string StepUpPattern = '/\A[a-z]{1,16}:[0-9]{1,12}\z/';

    /** How old a step-up may be at the signature's created time; equals Security\StepUp::MaxAgeSeconds. */
    public const int StepUpMaxAgeSeconds = 300;

    public const array RequestComponents = ['"@method"', '"@authority"', '"@path"', '"@query"', '"content-digest"'];

    public const array ResponseComponents = ['"@status"', '"content-digest"', '"signature";req;key="ops"'];

    public const string NoncePattern = '/^[A-Za-z0-9_-]{16,128}\z/';

    private const array DefaultPorts = ['http' => 80, 'https' => 443];

    public static function contentDigest(string $body): string
    {
        return 'sha-256=:'.base64_encode(hash('sha256', $body, true)).':';
    }

    /**
     * True when the header's sha-256 member matches the body. Other
     * algorithms are ignored; a missing or malformed header is false.
     */
    public static function digestMatches(?string $header, string $body): bool
    {
        if ($header === null) {
            return false;
        }

        $members = SignatureParameters::members($header);

        if ($members === null) {
            return false;
        }

        $expected = null;

        foreach ($members as [$key, $value]) {
            if ($key !== 'sha-256') {
                continue;
            }

            if ($expected !== null) {
                return false;
            }

            $expected = $value;
        }

        if ($expected === null || preg_match('/^:([A-Za-z0-9+\/]+={0,2}):\z/', $expected, $match) !== 1) {
            return false;
        }

        $bytes = base64_decode($match[1], true);

        return is_string($bytes) && hash_equals(hash('sha256', $body, true), $bytes);
    }

    /**
     * The signature base: one "{component}: {value}" line per covered
     * component, then the "@signature-params" line; no trailing newline.
     *
     * @param  array<string, string>  $values  keyed by serialized component identifier
     */
    public static function base(SignatureParameters $p, array $values): string
    {
        $lines = [];

        foreach ($p->components as $component) {
            $value = $values[$component] ?? null;

            if ($value === null) {
                throw new InvalidArgumentException("No value for the covered component {$component}.");
            }

            if (str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new InvalidArgumentException("The value for {$component} contains a line break.");
            }

            $lines[] = "{$component}: {$value}";
        }

        $params = $p->serialize();

        if (str_contains($params, "\r") || str_contains($params, "\n")) {
            throw new InvalidArgumentException('The signature parameters contain a line break.');
        }

        $lines[] = '"@signature-params": '.$params;

        return implode("\n", $lines);
    }

    /**
     * @return array<string, string>
     */
    public static function requestValues(string $method, string $authority, string $path, string $query, string $contentDigest, ?string $operatorHeader, ?string $stepUpHeader = null): array
    {
        $values = [
            '"@method"' => strtoupper($method),
            '"@authority"' => strtolower($authority),
            '"@path"' => $path,
            '"@query"' => '?'.$query,
            '"content-digest"' => $contentDigest,
        ];

        if ($operatorHeader !== null) {
            $values[self::OperatorComponent] = $operatorHeader;
        }

        if ($stepUpHeader !== null) {
            $values[self::StepUpComponent] = $stepUpHeader;
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    public static function responseValues(int $status, string $contentDigest, string $requestSignatureMember): array
    {
        return [
            '"@status"' => (string) $status,
            '"content-digest"' => $contentDigest,
            '"signature";req;key="ops"' => $requestSignatureMember,
        ];
    }

    /**
     * @return array<string, string> Content-Digest, Signature-Input, Signature and, with an operator, Ops-Operator and, with a step-up, Ops-Step-Up
     *
     * @throws InvalidArgumentException when $stepUp is malformed or comes without an operator
     */
    public static function signRequest(KeyPair $key, string $method, string $url, string $body, ?string $operator = null, ?int $created = null, ?string $nonce = null, ?string $stepUp = null): array
    {
        if ($stepUp !== null) {
            if (preg_match(self::StepUpPattern, $stepUp) !== 1) {
                throw new InvalidArgumentException('The step-up claim must be "{method}:{unix seconds}".');
            }

            if ($operator === null) {
                throw new InvalidArgumentException('A step-up claim needs an operator.');
            }
        }

        [$authority, $path, $query] = self::urlParts($url);
        $digest = self::contentDigest($body);
        $operatorHeader = $operator === null ? null : rawurlencode($operator);

        $components = self::RequestComponents;

        if ($operatorHeader !== null) {
            $components[] = self::OperatorComponent;
        }

        if ($stepUp !== null) {
            $components[] = self::StepUpComponent;
        }

        $p = new SignatureParameters(
            components: $components,
            created: $created ?? now()->getTimestamp(),
            keyId: $key->keyId(),
            nonce: $nonce ?? bin2hex(random_bytes(16)),
            alg: self::Algorithm,
            tag: self::RequestTag,
        );

        $signature = $key->sign(self::base($p, self::requestValues($method, $authority, $path, $query, $digest, $operatorHeader, $stepUp)));

        $headers = [
            'Content-Digest' => $digest,
            'Signature-Input' => self::inputHeader($p),
            'Signature' => self::signatureHeader($signature),
        ];

        if ($operatorHeader !== null) {
            $headers['Ops-Operator'] = $operatorHeader;
        }

        if ($stepUp !== null) {
            $headers['Ops-Step-Up'] = $stepUp;
        }

        return $headers;
    }

    /**
     * @return array<string, string> Content-Digest, Signature-Input and Signature
     */
    public static function signResponse(KeyPair $key, int $status, string $body, string $requestSignatureMember, int $created): array
    {
        $digest = self::contentDigest($body);

        $p = new SignatureParameters(
            components: self::ResponseComponents,
            created: $created,
            keyId: $key->keyId(),
            alg: self::Algorithm,
            tag: self::ResponseTag,
        );

        $signature = $key->sign(self::base($p, self::responseValues($status, $digest, $requestSignatureMember)));

        return [
            'Content-Digest' => $digest,
            'Signature-Input' => self::inputHeader($p),
            'Signature' => self::signatureHeader($signature),
        ];
    }

    public static function inputHeader(SignatureParameters $p, string $label = self::Label): string
    {
        return "{$label}={$p->serialize()}";
    }

    public static function signatureHeader(string $bytes, string $label = self::Label): string
    {
        return "{$label}=:".base64_encode($bytes).':';
    }

    /** The label's ":b64:" member of a Signature header, verbatim. */
    public static function signatureMember(string $header, string $label = self::Label): ?string
    {
        $member = SignatureParameters::member($header, $label);

        return $member !== null && preg_match('/^:[A-Za-z0-9+\/]*={0,2}:\z/', $member) === 1 ? $member : null;
    }

    /** The signature bytes of a ":b64:" member: strict base64, exactly 64 bytes. */
    public static function signatureBytes(string $member): ?string
    {
        if (preg_match('/^:([A-Za-z0-9+\/]*={0,2}):\z/', $member, $match) !== 1) {
            return null;
        }

        $bytes = base64_decode($match[1], true);

        return is_string($bytes) && strlen($bytes) === KeyPair::SignatureBytes ? $bytes : null;
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function verify(string $publicKey, SignatureParameters $p, array $values, string $signature): bool
    {
        try {
            $base = self::base($p, $values);
        } catch (InvalidArgumentException) {
            return false;
        }

        return KeyPair::verify($publicKey, $base, $signature);
    }

    /**
     * @return array{0: string, 1: string, 2: string} authority, path, raw query
     */
    private static function urlParts(string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'], $parts['scheme'])) {
            throw new InvalidArgumentException('An absolute http(s) URL is required.');
        }

        $scheme = strtolower($parts['scheme']);
        $authority = strtolower($parts['host']);

        if (isset($parts['port']) && $parts['port'] !== (self::DefaultPorts[$scheme] ?? null)) {
            $authority .= ':'.$parts['port'];
        }

        $path = $parts['path'] ?? '';

        return [$authority, $path === '' ? '/' : $path, $parts['query'] ?? ''];
    }
}
