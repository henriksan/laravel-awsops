<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Illuminate\Testing\TestResponse;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Signing\SignatureParameters;

/**
 * Signs agent requests the way a console does, or with chosen parameters
 * (so key A can sign while claiming key B's id), and checks the agent's
 * response signatures.
 */
final class AgentSigner
{
    /**
     * @param  array{created?: int, nonce?: string, keyid?: string, alg?: string, tag?: string, components?: list<string>}  $override
     * @return array<string, string>
     */
    public static function headers(KeyPair $key, string $method, string $url, string $body = '', ?string $operator = null, array $override = [], ?string $stepUp = null): array
    {
        if ($override === []) {
            return HttpMessageSignature::signRequest($key, $method, $url, $body, $operator, stepUp: $stepUp);
        }

        $parts = parse_url($url);
        $authority = strtolower((string) ($parts['host'] ?? 'localhost')).(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $query = $parts['query'] ?? '';
        $digest = HttpMessageSignature::contentDigest($body);
        $operatorHeader = $operator === null ? null : rawurlencode($operator);

        $components = $override['components'] ?? [
            ...HttpMessageSignature::RequestComponents,
            ...($operatorHeader === null ? [] : [HttpMessageSignature::OperatorComponent]),
            ...($stepUp === null ? [] : [HttpMessageSignature::StepUpComponent]),
        ];

        $p = new SignatureParameters(
            components: $components,
            created: $override['created'] ?? now()->getTimestamp(),
            keyId: $override['keyid'] ?? $key->keyId(),
            nonce: $override['nonce'] ?? bin2hex(random_bytes(16)),
            alg: $override['alg'] ?? HttpMessageSignature::Algorithm,
            tag: $override['tag'] ?? HttpMessageSignature::RequestTag,
        );

        $values = HttpMessageSignature::requestValues($method, $authority, $path, $query, $digest, $operatorHeader, $stepUp);
        // Components outside the request values (e.g. "x-foo") are signed with a fixed value.
        foreach ($components as $component) {
            $values[$component] ??= 'x';
        }

        $headers = [
            'Content-Digest' => $digest,
            'Signature-Input' => HttpMessageSignature::inputHeader($p),
            'Signature' => HttpMessageSignature::signatureHeader($key->sign(HttpMessageSignature::base($p, $values))),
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
     * Null when the response carries a valid agent signature bound to the
     * request's signature member; otherwise what is wrong.
     */
    public static function responseSignatureProblem(string $agentPublicKey, TestResponse $response, string $requestSignatureMember): ?string
    {
        $input = $response->headers->get('Signature-Input');
        $signature = $response->headers->get('Signature');
        $digest = $response->headers->get('Content-Digest');

        if ($input === null || $signature === null || $digest === null) {
            return 'missing headers';
        }

        $p = SignatureParameters::parse($input, HttpMessageSignature::Label);

        if ($p === null) {
            return 'unparseable Signature-Input';
        }

        if ($p->tag !== HttpMessageSignature::ResponseTag || $p->alg !== HttpMessageSignature::Algorithm) {
            return 'wrong tag or alg';
        }

        if ($p->keyId !== KeyPair::fingerprint($agentPublicKey)) {
            return 'wrong keyid';
        }

        if ($p->components !== HttpMessageSignature::ResponseComponents) {
            return 'wrong components';
        }

        $age = now()->getTimestamp() - $p->created;

        if ($age < 0 || $age > HttpMessageSignature::MaxAgeSeconds) {
            return 'created out of range';
        }

        $content = (string) $response->baseResponse->getContent();

        if (! HttpMessageSignature::digestMatches($digest, $content)) {
            return 'digest mismatch';
        }

        $member = HttpMessageSignature::signatureMember($signature);
        $bytes = $member === null ? null : HttpMessageSignature::signatureBytes($member);

        if ($bytes === null) {
            return 'malformed Signature';
        }

        $values = HttpMessageSignature::responseValues($response->getStatusCode(), $digest, $requestSignatureMember);

        return HttpMessageSignature::verify($agentPublicKey, $p, $values, $bytes) ? null : 'bad signature';
    }
}
