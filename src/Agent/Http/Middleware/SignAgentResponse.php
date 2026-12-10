<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\PairingRequest;
use LaravelAwsOps\Agent\SecretScrubber;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Wraps every agent route. Without this app's own key nothing runs (503).
 * After the action, a server error's body is replaced, the answer is swept
 * for this app's secret values (fail closed), and signed with the app's
 * key, bound to the request's signature, only for a verified call (a
 * trusted console key) or for a pairing whose code was accepted. Every
 * other answer, pairing refusals before the code is accepted included,
 * goes out unsigned: the app's key never signs for a caller who proved
 * nothing.
 */
final class SignAgentResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $key = app(AppKeys::class)->current();
        } catch (Throwable) {
            $key = null;
        }

        if (! $key instanceof KeyPair) {
            return AgentResponse::notReady();
        }

        /** @var Response $response */
        $response = $next($request);

        if (($response->getStatusCode() >= 500 || $response->getContent() === false) && ! self::isOwnUnavailable($response)) {
            $response = AgentResponse::serverError();
        }

        $response = self::sweep($response);
        $response->headers->set('Cache-Control', 'no-store');

        $requestSignatureMember = AgentCall::of($request)->requestSignatureMember
            ?? PairingRequest::accepted($request)?->requestSignatureMember;

        if ($requestSignatureMember === null) {
            return $response;
        }

        $headers = HttpMessageSignature::signResponse(
            $key,
            $response->getStatusCode(),
            (string) $response->getContent(),
            $requestSignatureMember,
            now()->getTimestamp(),
        );

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /** VerifyAgentSignature's own 503 when the nonce store is down: kept as it is. */
    private static function isOwnUnavailable(Response $response): bool
    {
        return $response->getStatusCode() === 503
            && $response->getContent() === AgentResponse::unavailable()->getContent();
    }

    private static function sweep(Response $response): Response
    {
        try {
            $scrubber = app(SecretScrubber::class);

            if ($response instanceof JsonResponse) {
                $response->setData($scrubber->scrubData($response->getData(true)));

                return $response;
            }

            $content = (string) $response->getContent();

            if (json_validate($content)) {
                $response->setContent(json_encode($scrubber->scrubData(json_decode($content, true)), JSON_THROW_ON_ERROR));
            } else {
                $response->setContent($scrubber->scrubText($content));
            }

            return $response;
        } catch (Throwable) {
            return AgentResponse::serverError();
        }
    }
}
