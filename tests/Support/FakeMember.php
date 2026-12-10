<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Signing\SignatureParameters;

/**
 * A member app faked at the HTTP layer, for page tests that run without
 * the agent role: every answer is signed by $key and bound to the
 * request's signature. v1/pair answers as a successful pairing that
 * pinned the requesting console key; anything else answers
 * {state ok, data {}}. $answer may replace the body and status.
 */
final class FakeMember
{
    /**
     * @param  (Closure(ClientRequest): (array{0: array<array-key, mixed>, 1: int}|null))|null  $answer
     */
    public static function fake(string $host, KeyPair $key, ?Closure $answer = null): void
    {
        Http::fake(["{$host}/*" => static function (ClientRequest $request) use ($key, $answer) {
            $signature = (string) ($request->header('Signature')[0] ?? '');
            $input = (string) ($request->header('Signature-Input')[0] ?? '');
            $consoleKeyId = SignatureParameters::parse($input, HttpMessageSignature::Label)?->keyId;

            $body = str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/ops-agent/v1/pair')
                ? ['state' => 'ok', 'data' => [
                    'key_id' => $key->keyId(),
                    'public_key' => $key->publicKeyBase64(),
                    'console_key_id' => $consoleKeyId,
                    'name' => 'Member',
                    'environment' => 'production',
                ]]
                : ['state' => 'ok', 'data' => (object) []];
            $status = 200;

            if ($answer !== null && ($replaced = $answer($request)) !== null) {
                [$body, $status] = $replaced;
            }

            $content = (string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $member = (string) HttpMessageSignature::signatureMember($signature);

            return Http::response($content, $status, [
                'Content-Type' => 'application/json',
                ...HttpMessageSignature::signResponse($key, $status, $content, $member, now()->getTimestamp()),
            ]);
        }]);
    }
}
