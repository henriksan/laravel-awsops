<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingRequest;
use LaravelAwsOps\Agent\StepUpClaim;
use LaravelAwsOps\Agent\TrustedConsoles;
use LaravelAwsOps\OpsServiceProvider;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Signing\SignatureParameters;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Verifies the RFC 9421 Ed25519 signature of an agent request: the
 * mandated components (method, authority, path, raw query, content digest
 * and, when present, the operator and the operator's step-up claim), a trusted console key (configured or
 * paired; an unreadable paired list answers 503), created within
 * the last 60 seconds and a nonce used once. A step-up claim needs a
 * covered operator and must be at most 300 seconds older than created and
 * never newer; pairing mode ignores it. Every failure is the same
 * 401; the reason goes to an info log as a fixed word, never a header value.
 *
 * In pairing mode (only POST v1/pair) the key is not looked up among the
 * trusted keys: it is the console_public_key in the body, and the
 * signature's keyid must be its fingerprint, so the signature proves the
 * caller holds that key. The request is then marked a PairingRequest, not
 * an AgentCall: the pair endpoint still has to accept its one-time code.
 */
final class VerifyAgentSignature
{
    private const string KeyIdPattern = '/^[0-9a-f]{64}\z/';

    private const string OperatorPattern = '/^[A-Za-z0-9%._~-]{1,1024}\z/';

    private const int OperatorMaxLength = 255;

    public const string ConsoleMode = 'console';

    public const string PairingMode = 'pairing';

    public function handle(Request $request, Closure $next, string $mode = self::ConsoleMode): Response
    {
        if ($mode !== self::ConsoleMode && $mode !== self::PairingMode) {
            return self::refuse('mode');
        }

        $input = self::single($request, 'Signature-Input');
        $signature = self::single($request, 'Signature');
        $digest = self::single($request, 'Content-Digest');

        if ($input === null || $signature === null || $digest === null) {
            return self::refuse('headers');
        }

        $params = SignatureParameters::parse($input, HttpMessageSignature::Label);

        if ($params === null) {
            return self::refuse('parameters');
        }

        if ($params->alg !== HttpMessageSignature::Algorithm
            || $params->tag !== HttpMessageSignature::RequestTag
            || $params->nonce === null
            || preg_match(HttpMessageSignature::NoncePattern, $params->nonce) !== 1
            || preg_match(self::KeyIdPattern, $params->keyId) !== 1) {
            return self::refuse('parameters');
        }

        $allowed = [...HttpMessageSignature::RequestComponents, HttpMessageSignature::OperatorComponent, HttpMessageSignature::StepUpComponent];

        if (array_diff(HttpMessageSignature::RequestComponents, $params->components) !== []
            || array_diff($params->components, $allowed) !== []) {
            return self::refuse('components');
        }

        $operatorHeaders = $request->headers->all(HttpMessageSignature::OperatorHeader);
        $operatorCovered = in_array(HttpMessageSignature::OperatorComponent, $params->components, true);

        if (count($operatorHeaders) > 1
            || ($operatorHeaders !== [] && ! $operatorCovered)
            || ($operatorHeaders === [] && $operatorCovered)
            || ($request->isMethod('POST') && ! $operatorCovered)) {
            return self::refuse('operator');
        }

        $operatorHeader = $operatorHeaders === [] ? null : (string) $operatorHeaders[0];
        $operator = null;

        if ($operatorHeader !== null) {
            $operator = self::operator($operatorHeader);

            if ($operator === null) {
                return self::refuse('operator');
            }
        }

        $stepUpHeaders = $request->headers->all(HttpMessageSignature::StepUpHeader);
        $stepUpCovered = in_array(HttpMessageSignature::StepUpComponent, $params->components, true);

        if (count($stepUpHeaders) > 1
            || ($stepUpHeaders !== [] && ! $stepUpCovered)
            || ($stepUpHeaders === [] && $stepUpCovered)
            || ($stepUpHeaders !== [] && ! $operatorCovered)) {
            return self::refuse('step-up');
        }

        $stepUpHeader = $stepUpHeaders === [] ? null : (string) $stepUpHeaders[0];
        $stepUp = null;

        if ($stepUpHeader !== null) {
            $stepUp = StepUpClaim::parse($stepUpHeader);

            // Against the signed created, never now(): the claim cannot be re-dated.
            if ($stepUp === null
                || $stepUp->at > $params->created
                || $params->created - $stepUp->at > HttpMessageSignature::StepUpMaxAgeSeconds) {
                return self::refuse('step-up');
            }
        }

        $console = null;

        if ($mode === self::PairingMode) {
            if (! $request->isMethod('POST')) {
                return self::refuse('method');
            }

            $publicKey = self::pairingKey($request, $params->keyId);

            if ($publicKey === null) {
                return self::refuse('key');
            }
        } else {
            try {
                $consoles = TrustedConsoles::from(config(), app(PairedConsoles::class));
            } catch (Throwable) {
                Log::info('ops-agent refused a request: paired consoles unavailable');

                return AgentResponse::unavailable();
            }

            $console = $consoles->find($params->keyId);

            if ($console === null) {
                return self::refuse('key');
            }

            $publicKey = $console->publicKey;
        }

        $now = now()->getTimestamp();

        if ($params->created > $now || $now - $params->created > HttpMessageSignature::MaxAgeSeconds) {
            return self::refuse('time');
        }

        if (! HttpMessageSignature::digestMatches($digest, $request->getContent())) {
            return self::refuse('digest');
        }

        $authority = self::authority($request);

        if ($authority === null) {
            return self::refuse('authority');
        }

        $path = strtok($request->getRequestUri(), '?');

        $values = HttpMessageSignature::requestValues(
            $request->getMethod(),
            $authority,
            $path === false ? '/' : $path,
            (string) $request->server->get('QUERY_STRING', ''),
            $digest,
            $operatorHeader,
            $stepUpHeader,
        );

        $member = HttpMessageSignature::signatureMember($signature);
        $bytes = $member === null ? null : HttpMessageSignature::signatureBytes($member);

        if ($member === null || $bytes === null
            || ! HttpMessageSignature::verify($publicKey, $params, $values, $bytes)) {
            return self::refuse('signature');
        }

        try {
            $fresh = Cache::store(config('ops.agent.cache_store'))->add(
                'ops-agent:nonce:'.hash('sha256', $params->keyId.'|'.$params->nonce),
                true,
                HttpMessageSignature::NonceSeconds,
            );
        } catch (Throwable) {
            Log::info('ops-agent refused a request: nonce store unavailable');

            return AgentResponse::unavailable();
        }

        if (! $fresh) {
            return self::refuse('replayed');
        }

        if ($console === null) {
            $request->attributes->set(PairingRequest::Attribute, new PairingRequest(
                $params->keyId,
                $publicKey,
                (string) $operator,
                $member,
            ));

            return $next($request);
        }

        $request->attributes->set(AgentCall::Attribute, new AgentCall(
            $console,
            $operator,
            $console->effectiveScopes(TrustedConsoles::cap(config())),
            $member,
            stepUp: $stepUp,
        ));

        return $next($request);
    }

    /**
     * The raw console_public_key from the body when it is a valid key whose
     * fingerprint is the signature's keyid; otherwise null.
     */
    private static function pairingKey(Request $request, string $keyId): ?string
    {
        $body = json_decode($request->getContent(), true, 8);

        if (! is_array($body) || ! is_string($body['console_public_key'] ?? null)) {
            return null;
        }

        $raw = KeyPair::publicKeyFromBase64($body['console_public_key']);

        return $raw !== null && hash_equals(KeyPair::fingerprint($raw), $keyId) ? $raw : null;
    }

    /** The header's value when it is present exactly once. */
    private static function single(Request $request, string $name): ?string
    {
        $values = $request->headers->all(strtolower($name));

        return count($values) === 1 && is_string($values[0]) ? $values[0] : null;
    }

    /**
     * The decoded operator name: valid UTF-8, no control characters,
     * trimmed, non-empty, at most 255 characters.
     */
    private static function operator(string $header): ?string
    {
        if (preg_match(self::OperatorPattern, $header) !== 1) {
            return null;
        }

        $decoded = rawurldecode($header);

        if (! mb_check_encoding($decoded, 'UTF-8') || preg_match('/\p{Cc}/u', $decoded) !== 0) {
            return null;
        }

        $name = trim($decoded);

        return $name === '' ? null : mb_substr($name, 0, self::OperatorMaxLength);
    }

    /**
     * The authority from the raw Host header, never X-Forwarded-Host: a
     * trusted proxy (TrustProxies::at('*') behind an ALB) would otherwise let
     * the client choose it and replay one member's request to another. The
     * default port for the scheme is dropped, as signRequest drops it.
     * With ops.agent.host set, the raw Host (port removed) must equal it:
     * the route binding matches getHost(), which follows X-Forwarded-Host
     * under a trusted proxy, so both checks must read the same host.
     */
    private static function authority(Request $request): ?string
    {
        $host = strtolower(trim((string) $request->headers->get('host', '')));

        if ($host === '') {
            return null;
        }

        $bound = OpsServiceProvider::agentHost();

        if ($bound !== null && preg_replace('/:\d*\z/', '', $host) !== $bound) {
            return null;
        }

        $defaultPort = $request->getScheme() === 'https' ? ':443' : ':80';

        if (str_ends_with($host, $defaultPort)) {
            $host = substr($host, 0, -strlen($defaultPort));
        }

        return $host === '' ? null : $host;
    }

    private static function refuse(string $reason): Response
    {
        Log::info("ops-agent refused a request: {$reason}");

        return AgentResponse::unauthorized();
    }
}
