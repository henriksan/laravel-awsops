<?php

declare(strict_types=1);

namespace LaravelAwsOps\Remote;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Signing\SignatureParameters;
use RuntimeException;

/**
 * Calls an agent from the console side.
 *
 * Each request is signed with this app's key (RFC 9421, Ed25519). An answer
 * is trusted only when the pinned $agentPublicKey signed it, bound to this
 * request's signature, within the last 60 seconds and over the exact body;
 * signed refusals come back as replies, anything else throws
 * UntrustedAgentResponse. Redirects are never followed.
 *
 * pair() is trust on first use: the console learns the agent's key from the
 * answer to a one-time code, over TLS. The answer must be signed by the key
 * it names, bound to the request, and must name this console's key; the
 * operator still compares fingerprints on both sides (ops:pair shows the
 * agent's, ops:pair --list the console's), which is the defence against a
 * man in the middle holding a valid certificate.
 *
 * send() is prepare() (every check, then the signature), dispatch() (the
 * only place request options are set) and receive() (verification); the
 * three are public so callers can send several calls in one Http::pool.
 * A call's timeout (connect and total) defaults to TimeoutSeconds;
 * pairing always uses TimeoutSeconds.
 *
 * Callers on the console must require step-up and audit every write
 * (Sprint 6); this client does neither.
 */
final class AgentClient
{
    public const int TimeoutSeconds = 10;

    public const string PairPath = 'v1/pair';

    private const string PathPattern = '/^v1\/[a-z0-9\/._-]*\z/i';

    public function __construct(private readonly AppKeys $keys) {}

    /**
     * Check, sign, send and verify one call, with $timeout (default
     * TimeoutSeconds) as both the connect and the total timeout.
     *
     * @param  string  $agentPublicKey  the agent's pinned public key, base64
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>|null  $json
     * @param  string|null  $stepUp  the operator's step-up "{method}:{unix seconds}", signed with the operator
     *
     * @throws InvalidArgumentException on bad input, before anything is sent
     * @throws RuntimeException when this app has no signing key
     * @throws UntrustedAgentResponse when the answer fails verification
     * @throws ConnectionException
     */
    public function send(string $baseUrl, string $agentPublicKey, string $method, string $path, array $query = [], ?array $json = null, ?string $operator = null, ?string $stepUp = null, int|float|null $timeout = null): AgentReply
    {
        $prepared = $this->prepare($baseUrl, $agentPublicKey, $method, $path, $query, $json, $operator, $stepUp);
        $response = $this->dispatch(Http::createPendingRequest(), $prepared, $timeout ?? self::TimeoutSeconds);

        if (! $response instanceof Response) {
            throw new RuntimeException('A synchronous agent request returned a promise.');
        }

        return $this->receive($prepared, $response);
    }

    /**
     * Run every check send() runs (base URL, pinned key, path, method,
     * signing key) and sign the request. Nothing is sent.
     *
     * @param  string  $agentPublicKey  the agent's pinned public key, base64
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>|null  $json
     * @param  string|null  $stepUp  the operator's step-up "{method}:{unix seconds}", signed with the operator
     *
     * @throws InvalidArgumentException on bad input
     * @throws RuntimeException when this app has no signing key
     */
    public function prepare(string $baseUrl, string $agentPublicKey, string $method, string $path, array $query = [], ?array $json = null, ?string $operator = null, ?string $stepUp = null): PreparedAgentRequest
    {
        self::assertBaseUrl($baseUrl);

        $pinned = KeyPair::publicKeyFromBase64($agentPublicKey);

        if ($pinned === null) {
            throw new InvalidArgumentException('The pinned agent public key must be base64 of 32 bytes.');
        }

        if (preg_match(self::PathPattern, $path) !== 1 || str_contains($path, '..')) {
            throw new InvalidArgumentException('The agent path must be a v1/ path.');
        }

        $method = strtoupper($method);

        if (! in_array($method, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException('Only GET and POST are sent to an agent.');
        }

        $key = $this->keys->current()
            ?? throw new RuntimeException('This app has no signing key: run php artisan ops:keys.');

        $url = rtrim($baseUrl, '/').'/ops-agent/'.$path;

        if ($query !== []) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        $headers = HttpMessageSignature::signRequest($key, $method, $url, $body, $operator, stepUp: $stepUp);

        return new PreparedAgentRequest(
            $method,
            $url,
            $body,
            $headers,
            $pinned,
            KeyPair::fingerprint($pinned),
            (string) HttpMessageSignature::signatureMember($headers['Signature']),
        );
    }

    /**
     * Send a prepared request on $request: a plain pending request answers
     * a Response, one from an Http::pool a promise. The only place the
     * options of a call to an agent are set; $timeout is both the connect
     * and the total timeout, and redirects are never followed.
     */
    public function dispatch(PendingRequest $request, PreparedAgentRequest $prepared, int|float $timeout): Response|PromiseInterface
    {
        return $request->withHeaders($prepared->headers)
            ->accept('application/json')
            ->withBody($prepared->body, 'application/json')
            ->timeout($timeout)
            ->connectTimeout($timeout)
            ->withoutRedirecting()
            ->send($prepared->method, $prepared->url);
    }

    /**
     * Verify the answer to a prepared request and decode it.
     *
     * @throws UntrustedAgentResponse when the answer fails verification
     */
    public function receive(PreparedAgentRequest $prepared, Response $response): AgentReply
    {
        $this->verify($response, $prepared->pinnedPublicKey, $prepared->agentKeyId, $prepared->requestSignatureMember);

        $decoded = $response->json();

        return new AgentReply($response->status(), is_array($decoded) ? $decoded : [], $prepared->agentKeyId);
    }

    /**
     * Pair with an agent: send its one-time code and this app's public key
     * in a body signed with this app's key, and learn the agent's key from
     * the answer. The answer is trusted only when the key it names signed
     * it, bound to this request, and (when 2xx) it pinned this app's key.
     * A refused code comes back unsigned (UntrustedAgentResponse with the
     * status); a signed refusal (409) comes back as a reply.
     *
     * @throws InvalidArgumentException on a bad base URL, before anything is sent
     * @throws RuntimeException when this app has no signing key
     * @throws UntrustedAgentResponse when the answer fails verification
     * @throws ConnectionException
     */
    public function pair(string $baseUrl, #[\SensitiveParameter] string $code, string $operator): AgentReply
    {
        self::assertBaseUrl($baseUrl);

        $key = $this->keys->current()
            ?? throw new RuntimeException('This app has no signing key: run php artisan ops:keys.');

        $url = rtrim($baseUrl, '/').'/ops-agent/'.self::PairPath;

        $body = json_encode([
            'code' => $code,
            'console_public_key' => $key->publicKeyBase64(),
            'console_name' => mb_substr((string) config('app.name'), 0, 100),
        ], JSON_THROW_ON_ERROR);

        $headers = HttpMessageSignature::signRequest($key, 'POST', $url, $body, $operator);

        $response = Http::withHeaders($headers)
            ->accept('application/json')
            ->withBody($body, 'application/json')
            ->timeout(self::TimeoutSeconds)
            ->connectTimeout(self::TimeoutSeconds)
            ->withoutRedirecting()
            ->send('POST', $url);

        $status = $response->status();

        if ($response->header('Signature-Input') === '' && $response->header('Signature') === '') {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::Unsigned, $status);
        }

        $decoded = $response->json();
        $data = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $raw = is_string($data['public_key'] ?? null) ? KeyPair::publicKeyFromBase64($data['public_key']) : null;

        if ($raw === null) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::UnexpectedAnswer, $status);
        }

        $keyId = KeyPair::fingerprint($raw);
        $requestMember = (string) HttpMessageSignature::signatureMember($headers['Signature']);

        $this->verify($response, $raw, $keyId, $requestMember);

        if ($response->successful()) {
            $named = $data['key_id'] ?? null;
            $pinned = $data['console_key_id'] ?? null;

            if (! is_string($named) || ! hash_equals($keyId, $named) || ! is_string($pinned) || ! hash_equals($key->keyId(), $pinned)) {
                throw new UntrustedAgentResponse(UntrustedAgentResponse::UnexpectedAnswer, $status);
            }
        }

        /** @var array<array-key, mixed> $decoded */
        return new AgentReply($status, $decoded, $keyId);
    }

    private static function assertBaseUrl(string $baseUrl): void
    {
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        $host = parse_url($baseUrl, PHP_URL_HOST);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true) || ! is_string($host) || $host === '') {
            throw new InvalidArgumentException('The agent base URL must be an http or https URL with a host.');
        }
    }

    private function verify(Response $response, string $pinned, string $keyId, string $requestMember): void
    {
        $status = $response->status();
        $input = $response->header('Signature-Input');
        $signature = $response->header('Signature');
        $digest = $response->header('Content-Digest');

        if ($input === '' && $signature === '') {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::Unsigned, $status);
        }

        $p = SignatureParameters::parse($input, HttpMessageSignature::Label);

        if ($p === null || $p->alg !== HttpMessageSignature::Algorithm || $p->tag !== HttpMessageSignature::ResponseTag) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::MalformedSignature, $status);
        }

        if ($p->components !== HttpMessageSignature::ResponseComponents) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::MalformedSignature, $status);
        }

        if (! hash_equals($keyId, $p->keyId)) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::WrongKey, $status);
        }

        $age = now()->getTimestamp() - $p->created;

        if ($age < 0 || $age > HttpMessageSignature::MaxAgeSeconds) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::Stale, $status);
        }

        if (! HttpMessageSignature::digestMatches($digest === '' ? null : $digest, $response->body())) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::DigestMismatch, $status);
        }

        $member = HttpMessageSignature::signatureMember($signature);
        $bytes = $member === null ? null : HttpMessageSignature::signatureBytes($member);

        if ($bytes === null) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::MalformedSignature, $status);
        }

        $values = HttpMessageSignature::responseValues($status, $digest, $requestMember);

        // A signature that fails here may be valid for another request; the
        // client cannot tell which, so both cases are a bad signature.
        if (! HttpMessageSignature::verify($pinned, $p, $values, $bytes)) {
            throw new UntrustedAgentResponse(UntrustedAgentResponse::BadSignature, $status);
        }
    }
}
