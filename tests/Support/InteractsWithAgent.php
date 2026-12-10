<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Signing\KeyPair;
use RuntimeException;

/**
 * Boots the agent with a trusted console key and sends signed requests.
 * Test files add it with uses(InteractsWithAgent::class).
 */
trait InteractsWithAgent
{
    protected ?KeyPair $consoleKey = null;

    private ?string $lastSignatureMember = null;

    /**
     * @return list<string>
     */
    protected static function allScopes(): array
    {
        return array_map(static fn (Scope $scope): string => $scope->value, Scope::cases());
    }

    /**
     * Boot the agent role with this cap and one console key with these
     * grants, migrate and create the app's own key pair.
     *
     * @param  list<string>|null  $cap  null: every scope
     * @param  list<string>|null  $grants  null: every scope
     * @param  array<string, mixed>  $config
     */
    protected function bootAgent(?array $cap = null, ?array $grants = null, array $config = [], ?KeyPair $consoleKey = null): KeyPair
    {
        $key = $consoleKey ?? KeyPair::generate();

        $this->rebootWith(agent: true, config: [
            'ops.agent.scopes' => $cap ?? self::allScopes(),
            'ops.agent.consoles' => [['public_key' => $key->publicKeyBase64(), 'scopes' => $grants ?? self::allScopes()]],
            ...$config,
        ]);

        $this->migrateSettingsTable();
        app(AppKeys::class)->create();

        return $this->consoleKey = $key;
    }

    protected function agentUrl(string $pathAndQuery): string
    {
        if (str_starts_with($pathAndQuery, 'http://') || str_starts_with($pathAndQuery, 'https://')) {
            return $pathAndQuery;
        }

        return 'http://localhost'.(str_starts_with($pathAndQuery, '/') ? $pathAndQuery : '/ops-agent/'.$pathAndQuery);
    }

    /**
     * @param  array<string, mixed>  $override
     * @param  array<string, string>  $server
     */
    protected function agentGet(string $pathAndQuery, ?KeyPair $key = null, array $override = [], array $server = []): TestResponse
    {
        $url = $this->agentUrl($pathAndQuery);
        $headers = AgentSigner::headers($key ?? $this->requireConsoleKey(), 'GET', $url, '', null, $override);

        return $this->agentSend('GET', $url, $headers, '', $server);
    }

    /**
     * Unless $stepUp is given, a request naming an operator carries a fresh
     * TOTP step-up claim, as the console signs every write; stepUp: null
     * sends none.
     *
     * @param  array<array-key, mixed>|string  $body
     * @param  array<string, mixed>  $override
     * @param  array<string, string>  $server
     */
    protected function agentPost(string $path, array|string $body, ?string $operator = 'Operator One', ?KeyPair $key = null, array $override = [], array $server = [], string|false|null $stepUp = false): TestResponse
    {
        if ($stepUp === false) {
            $stepUp = $operator === null ? null : 'totp:'.now()->getTimestamp();
        }

        $url = $this->agentUrl($path);
        $bytes = is_string($body) ? $body : (string) json_encode($body, JSON_THROW_ON_ERROR);
        $headers = AgentSigner::headers($key ?? $this->requireConsoleKey(), 'POST', $url, $bytes, $operator, $override, $stepUp);

        return $this->agentSend('POST', $url, $headers, $bytes, $server);
    }

    /**
     * POST v1/pair with this code and $key's public key in the body,
     * signed by $key (or as $override says), as a console pairs.
     *
     * @param  array<string, mixed>  $extra  merged into the body
     * @param  array<string, mixed>  $override
     * @param  array<string, string>  $server
     */
    protected function agentPair(KeyPair $key, string $code, array $extra = [], ?string $operator = 'Operator One', array $override = [], array $server = []): TestResponse
    {
        $body = (string) json_encode([
            'code' => $code,
            'console_public_key' => $key->publicKeyBase64(),
            'console_name' => 'Test console',
            ...$extra,
        ], JSON_THROW_ON_ERROR);

        $url = $this->agentUrl('v1/pair');
        $headers = AgentSigner::headers($key, 'POST', $url, $body, $operator, $override);

        return $this->agentSend('POST', $url, $headers, $body, $server);
    }

    /** Issue a one-time pairing code on this app, as ops:pair does. */
    protected function issuePairingCode(): string
    {
        return app(PairingCodes::class)->issue()->code;
    }

    /**
     * Send exactly these headers and body bytes, as server variables, so
     * no withHeaders() state leaks between calls.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $server
     */
    protected function agentSend(string $method, string $url, array $headers, string $body = '', array $server = []): TestResponse
    {
        $variables = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        foreach ($headers as $name => $value) {
            $variables['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $this->lastSignatureMember = isset($headers['Signature'])
            ? HttpMessageSignature::signatureMember($headers['Signature'])
            : null;

        return $this->call($method, $url, [], [], [], [...$variables, ...$server], $body);
    }

    /**
     * Fake the HTTP client so every outgoing request is replayed into this
     * app (headers as server variables, the exact body and raw query) and
     * the app's answer comes back. $tamper receives and returns
     * [content, status, headers] and may rewrite them first.
     *
     * @param  (Closure(array{0: string, 1: int, 2: array<string, list<string|null>>}, ClientRequest): array{0: string, 1: int, 2: array<string, list<string|null>|string>})|null  $tamper
     */
    protected function forwardHttpToAgent(?Closure $tamper = null): void
    {
        Http::fake(function (ClientRequest $request) use ($tamper) {
            $server = [];

            foreach ($request->headers() as $name => $values) {
                $key = strtoupper(str_replace('-', '_', $name));
                $value = implode(', ', $values);

                if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                    $server[$key] = $value;
                } else {
                    $server['HTTP_'.$key] = $value;
                }
            }

            $response = $this->call($request->method(), $request->url(), [], [], [], $server, $request->body());
            $answer = [(string) $response->baseResponse->getContent(), $response->getStatusCode(), $response->headers->all()];

            if ($tamper !== null) {
                $answer = $tamper($answer, $request);
            }

            return Http::response(...$answer);
        });
    }

    protected function lastRequestSignature(): string
    {
        return $this->lastSignatureMember ?? throw new RuntimeException('No signed request was sent.');
    }

    protected function agentPublicKey(): string
    {
        return (app(AppKeys::class)->current() ?? throw new RuntimeException('The agent has no key pair.'))->publicKey;
    }

    protected function assertAgentSigned(TestResponse $response): void
    {
        expect(AgentSigner::responseSignatureProblem($this->agentPublicKey(), $response, $this->lastRequestSignature()))->toBeNull();
    }

    protected function assertUnsigned(TestResponse $response): void
    {
        expect($response->headers->has('Signature'))->toBeFalse()
            ->and($response->headers->has('Signature-Input'))->toBeFalse();
    }

    private function requireConsoleKey(): KeyPair
    {
        return $this->consoleKey ?? throw new RuntimeException('Call bootAgent() first.');
    }
}
