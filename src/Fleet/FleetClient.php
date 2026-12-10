<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\AgentReply;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use RuntimeException;
use Throwable;

/**
 * The console's registry-aware way to call a registered app.
 *
 * Every call reads the app's row fresh and refuses, before anything is
 * sent: the self entry, a removed app, an untrusted app, a scope the
 * registry does not grant, and a URL AgentUrl refuses (plain http outside
 * local). An answer signed with another key than the pinned one, or with
 * a signature that does not verify against it, marks the app Untrusted:
 * saved, audited once (fleet.app_untrusted), and every later call is
 * refused. Recovery is remove and add again. Unsigned, stale, malformed,
 * digest-mismatch and connection failures leave the status alone.
 *
 * send() is prepare() (every refusal, then the signature), a dispatch
 * through AgentClient, and complete() (verification and trust); callers
 * may dispatch several prepared calls in one Http::pool.
 *
 * Callers must require step-up and audit their own writes; this client
 * only guards trust.
 */
final class FleetClient
{
    /** @var list<string> */
    public const array UntrustingReasons = [UntrustedAgentResponse::WrongKey, UntrustedAgentResponse::BadSignature];

    private const string PairingPrefix = 'v1/pairing/';

    public function __construct(
        private readonly AgentClient $client,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Prepare, send and complete one call, with $timeout (default
     * AgentClient::TimeoutSeconds) as both the connect and the total timeout.
     *
     * @param  Scope|null  $scope  null only for v1/pairing/ routes
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>|null  $json
     * @param  string|null  $stepUp  the operator's step-up "{method}:{unix seconds}", signed with the operator
     *
     * @throws FleetCallRefused before anything is sent
     * @throws InvalidArgumentException on bad input, before anything is sent
     * @throws RuntimeException when this app has no signing key
     * @throws UntrustedAgentResponse when the answer fails verification
     * @throws ConnectionException
     */
    public function send(OpsApp $app, ?Scope $scope, string $method, string $path, array $query = [], ?array $json = null, ?string $operator = null, ?string $stepUp = null, int|float|null $timeout = null): AgentReply
    {
        $call = $this->prepare($app, $scope, $method, $path, $query, $json, $operator, $stepUp);

        try {
            $result = $this->client->dispatch(Http::createPendingRequest(), $call->request, $timeout ?? AgentClient::TimeoutSeconds);
        } catch (Throwable $e) {
            $result = $e;
        }

        if ($result instanceof PromiseInterface) {
            throw new RuntimeException('A synchronous agent request returned a promise.');
        }

        return $this->complete($call, $result);
    }

    /**
     * Read the app fresh, refuse what may not be sent, and sign the call.
     * Nothing is sent.
     *
     * @param  Scope|null  $scope  null only for v1/pairing/ routes
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>|null  $json
     *
     * @throws FleetCallRefused
     * @throws InvalidArgumentException on bad input
     * @throws RuntimeException when this app has no signing key
     */
    public function prepare(OpsApp $app, ?Scope $scope, string $method, string $path, array $query = [], ?array $json = null, ?string $operator = null, ?string $stepUp = null): PreparedFleetCall
    {
        if ($app->isSelf() || ! $app->exists) {
            throw new FleetCallRefused(FleetCallRefused::SelfApp, (string) $app->key);
        }

        $fresh = OpsApp::query()->find($app->getKey());

        if (! $fresh instanceof OpsApp) {
            throw new FleetCallRefused(FleetCallRefused::Removed, $app->key);
        }

        if ($fresh->status !== AppStatus::Trusted) {
            throw new FleetCallRefused(FleetCallRefused::Untrusted, $fresh->key);
        }

        if ($scope === null) {
            if (! str_starts_with($path, self::PairingPrefix)) {
                throw new InvalidArgumentException('Only v1/pairing/ routes are sent without a scope.');
            }
        } elseif (! in_array($scope, $fresh->grantedScopes(), true)) {
            throw new FleetCallRefused(FleetCallRefused::ScopeNotGranted, $fresh->key);
        }

        if (AgentUrl::problem($fresh->base_url) !== null) {
            throw new FleetCallRefused(FleetCallRefused::InsecureUrl, $fresh->key);
        }

        return new PreparedFleetCall(
            $fresh,
            $this->client->prepare($fresh->base_url, $fresh->agent_public_key, $method, $path, $query, $json, $operator, $stepUp),
        );
    }

    /**
     * Finish a prepared call with what dispatching it gave: a Throwable
     * (as Http::pool returns a connection failure) is rethrown; a
     * response is verified. A wrong key or a bad signature marks the app
     * Untrusted; a verified answer records when the app was last seen.
     *
     * @throws UntrustedAgentResponse when the answer fails verification
     * @throws Throwable the failure it was given
     */
    public function complete(PreparedFleetCall $call, Response|Throwable $result): AgentReply
    {
        if ($result instanceof Throwable) {
            throw $result;
        }

        try {
            $reply = $this->client->receive($call->request, $result);
        } catch (UntrustedAgentResponse $e) {
            if (in_array($e->reason, self::UntrustingReasons, true)) {
                $this->markUntrusted($call->app, $e->reason);
            }

            throw $e;
        }

        // Through the query builder, so updated_at stays the last edit.
        OpsApp::query()->toBase()->where('id', $call->app->id)->update(['last_seen_at' => now()]);

        return $reply;
    }

    private function markUntrusted(OpsApp $app, string $reason): void
    {
        // Conditional on Trusted, so concurrent mismatches audit exactly once.
        $changed = OpsApp::query()
            ->whereKey($app->id)
            ->where('status', AppStatus::Trusted->value)
            ->update(['status' => AppStatus::Untrusted->value, 'untrusted_reason' => $reason]);

        if ($changed === 1) {
            $this->audit->record(
                AuditAction::FleetAppUntrusted,
                $app->key,
                ['reason' => $reason, 'pinned_key_id' => $app->agent_key_id],
                AuditStatus::Ok,
            );
        }
    }
}
