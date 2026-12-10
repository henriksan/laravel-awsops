<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use RuntimeException;

/**
 * Boots one app as the console and as the agent, and plays member apps
 * inside it: a request to a member's host is replayed into this app with
 * the SettingsStore swapped to that member's store and its config set,
 * so it answers with its own key, paired consoles and settings. Any other host is a stray
 * request. Test files add it with uses(InteractsWithFleet::class).
 */
trait InteractsWithFleet
{
    use InteractsWithConsole;

    /** @var array<string, MemberApp> by host */
    private array $fleetMembers = [];

    /**
     * @param  array<string, mixed>  $config
     */
    protected function bootFleet(array $config = []): KeyPair
    {
        $this->fleetMembers = [];

        $this->bootConsole([
            'ops.agent.scopes' => array_map(static fn (Scope $scope): string => $scope->value, Scope::cases()),
            'ops.agent.consoles' => [],
            ...$config,
        ], agent: true);

        $key = app(AppKeys::class)->create();

        Http::preventStrayRequests();
        Http::fake(fn (ClientRequest $request, array $options = []) => $this->answerAsMember($request, $options));

        return $key;
    }

    protected function member(string $host = 'member.test'): MemberApp
    {
        return $this->fleetMembers[$host] ??= new MemberApp($host);
    }

    /**
     * A Trusted registry row pinned to the member's key; the member trusts
     * this console's key.
     *
     * @param  list<string>  $scopes
     */
    protected function registerApp(MemberApp $member, string $key = 'portal', array $scopes = ['read'], string $scheme = 'https'): OpsApp
    {
        $console = app(AppKeys::class)->current() ?? throw new RuntimeException('Call bootFleet() first.');
        $member->trust($console);
        $memberKey = $member->key();

        return OpsApp::query()->create([
            'key' => $key,
            'name' => ucfirst($key),
            'base_url' => "{$scheme}://{$member->host}",
            'environment' => 'production',
            'agent_public_key' => $memberKey->publicKeyBase64(),
            'agent_key_id' => $memberKey->keyId(),
            'scopes' => $scopes,
            'status' => AppStatus::Trusted,
        ]);
    }

    /**
     * @param  array<string, mixed>  $options  the request options the client set
     * @return PromiseInterface|null null: a stray request
     */
    private function answerAsMember(ClientRequest $request, array $options = []): mixed
    {
        $member = $this->fleetMembers[(string) parse_url($request->url(), PHP_URL_HOST)] ?? null;

        if ($member === null) {
            return null;
        }

        $member->paths[] = (string) parse_url($request->url(), PHP_URL_PATH);
        $member->options[] = $options;

        if ($member->failFirst > 0) {
            $member->failFirst--;

            return Http::failedConnection();
        }

        if ($member->unreachable) {
            return Http::failedConnection();
        }

        $server = [];

        foreach ($request->headers() as $name => $values) {
            $header = strtoupper(str_replace('-', '_', $name));
            $value = implode(', ', $values);

            if ($header === 'CONTENT_TYPE' || $header === 'CONTENT_LENGTH') {
                $server[$header] = $value;
            } else {
                $server['HTTP_'.$header] = $value;
            }
        }

        $original = $this->app->make(SettingsStore::class);
        // The replayed call becomes the app's request; the console's is put
        // back after, so its URLs keep the console's host.
        $consoleRequest = $this->app->bound('request') ? $this->app->make('request') : null;
        $this->app->instance(SettingsStore::class, $member->settings);

        $consoleConfig = [];

        foreach (array_keys($member->config) as $name) {
            $consoleConfig[$name] = config()->get($name);
        }

        config()->set($member->config);

        // Livewire's test broker runs a component call without middleware;
        // the member's agent verifies and signs in its middleware.
        $middlewareDisabled = $this->app->bound('middleware.disable') ? $this->app->make('middleware.disable') : null;
        unset($this->app['middleware.disable']);

        try {
            $response = $this->call($request->method(), $request->url(), [], [], [], $server, $request->body());
        } finally {
            config()->set($consoleConfig);

            if ($consoleRequest !== null) {
                $this->app->instance('request', $consoleRequest);
            }
            $this->app->instance(SettingsStore::class, $original);

            if ($middlewareDisabled !== null) {
                $this->app->instance('middleware.disable', $middlewareDisabled);
            }
        }

        $answer = [(string) $response->baseResponse->getContent(), $response->getStatusCode(), $response->headers->all()];

        if ($member->tamper !== null) {
            $answer = ($member->tamper)($answer, $request);
        }

        if ($member->observe !== null) {
            ($member->observe)($answer, $request);
        }

        return Http::response(...$answer);
    }
}
