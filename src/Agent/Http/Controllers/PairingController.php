<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Agent\AgentCall;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingCodeCheck;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Agent\PairingRequest;
use LaravelAwsOps\Agent\TrustedConsoles;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use RuntimeException;
use Throwable;

/**
 * Pairing on the member. pair() trusts a console key that proved itself
 * (VerifyAgentSignature in pairing mode) and presents this app's one-time
 * code; refusals before the code is accepted go out unsigned and
 * identical. rotate(), retire() and unpair() let a paired key add its
 * successor, drop the key it replaced or remove itself. Every outcome is
 * audited here; the code never is.
 *
 * Bodies are decoded from the raw, digest-verified request content. The
 * router keeps controller instances, so the stores and keys are resolved
 * per call, not injected.
 */
final class PairingController
{
    public const string CodeRefused = 'The pairing code is wrong, expired or already used. Run php artisan ops:pair on this app for a new one.';

    private const string Scope = 'pairing';

    private const int MaxCodeLength = 64;

    public function __construct(
        private readonly AuditLog $audit,
    ) {}

    public function pair(Request $request): JsonResponse
    {
        $p = PairingRequest::of($request);

        if ($p === null) {
            return AgentResponse::unauthorized();
        }

        $body = self::body($request);
        $code = $body['code'] ?? null;

        if (! is_string($code) || $code === '' || strlen($code) > self::MaxCodeLength) {
            $check = PairingCodeCheck::Malformed;
        } else {
            try {
                $check = app(PairingCodes::class)->consume($code);
            } catch (Throwable) {
                Log::info('ops-agent refused a pairing: code store unavailable');

                return AgentResponse::unavailable();
            }
        }

        if ($check !== PairingCodeCheck::Accepted) {
            $this->refusePairing($p, $check->value);

            return AgentResponse::refused(self::CodeRefused, 403);
        }

        // From here on every answer is signed with this app's key.
        $p->accept($request);

        try {
            $paired = app(PairedConsoles::class);
            $trusted = TrustedConsoles::from(config(), $paired);
            $memberKey = $this->memberKey();
        } catch (Throwable) {
            Log::info('ops-agent refused a pairing: paired consoles unavailable');

            return AgentResponse::unavailable();
        }

        $alreadyPaired = $trusted->find($p->keyId)?->paired === true;

        $refusal = match (true) {
            $trusted->misconfigured => ['too many keys', 'This app trusts more than two console keys in total; fix ops.agent.consoles first.'],
            $trusted->has($p->keyId) && ! $alreadyPaired => ['already in config', "This console's key is already trusted through ops.agent.consoles."],
            ! $alreadyPaired && $trusted->count() >= TrustedConsoles::MaxKeys => ['too many keys', 'This app already trusts two console keys; unpair one (php artisan ops:unpair <key id>) and pair again.'],
            default => null,
        };

        if ($refusal !== null) {
            $this->refusePairing($p, $refusal[0]);

            return AgentResponse::refused($refusal[1], 409, $memberKey);
        }

        $name = $body['console_name'] ?? null;

        try {
            $console = $paired->add($p->publicKey, is_string($name) ? $name : null, $p->operator);
        } catch (Throwable) {
            Log::info('ops-agent refused a pairing: paired consoles unavailable');

            return AgentResponse::unavailable();
        }

        $this->audit->recordAgentCall(
            AuditAction::AgentPaired,
            $p->keyId,
            $p->operator,
            self::Scope,
            $p->keyId,
            ['label' => $console->label],
            AuditStatus::Succeeded,
        );

        return AgentResponse::ok([
            ...$memberKey,
            'console_key_id' => $p->keyId,
            'name' => mb_substr((string) config('app.name'), 0, 100),
            'environment' => app()->environment(),
        ]);
    }

    /** A paired key (K) introduces its successor (N), so both are trusted. */
    public function rotate(Request $request): JsonResponse
    {
        $call = AgentCall::of($request);

        if ($call === null) {
            return AgentResponse::unauthorized();
        }

        $current = $call->console->keyId;
        $body = self::body($request);
        $raw = is_string($body['public_key'] ?? null) ? KeyPair::publicKeyFromBase64($body['public_key']) : null;

        if ($raw === null) {
            $this->recordRotation($call, null, ['reason' => 'not a key'], AuditStatus::Refused);

            return AgentResponse::refused('public_key must be the base64 of a 32-byte Ed25519 public key.', 422);
        }

        $successor = KeyPair::fingerprint($raw);

        if ($successor === $current) {
            $this->recordRotation($call, $successor, ['reason' => 'same key'], AuditStatus::Refused);

            return AgentResponse::refused('The new key must differ from the key that signs this request.', 422);
        }

        try {
            $paired = app(PairedConsoles::class);
            $existing = $paired->find($successor);

            if ($existing !== null && $existing->replaces === $current) {
                $this->recordRotation($call, $successor, ['replaces' => $current], AuditStatus::Succeeded);

                return AgentResponse::ok(['console_key_id' => $successor, 'replaces' => $current]);
            }

            $trusted = TrustedConsoles::from(config(), $paired);

            if ($existing !== null || $trusted->has($successor)) {
                $this->recordRotation($call, $successor, ['reason' => 'already trusted'], AuditStatus::Refused);

                return AgentResponse::refused('That key is already trusted here.', 409);
            }

            if ($trusted->misconfigured || $trusted->count() + 1 > TrustedConsoles::MaxKeys) {
                $this->recordRotation($call, $successor, ['reason' => 'too many keys'], AuditStatus::Refused);

                return AgentResponse::refused('This app would trust more than two console keys; unpair one first.', 409);
            }

            $paired->add($raw, $paired->find($current)?->label, $call->operator, replaces: $current);
        } catch (Throwable) {
            Log::info('ops-agent refused a key rotation: paired consoles unavailable');

            return AgentResponse::unavailable();
        }

        $this->recordRotation($call, $successor, ['replaces' => $current], AuditStatus::Succeeded);

        return AgentResponse::ok(['console_key_id' => $successor, 'replaces' => $current]);
    }

    /** The successor (N) drops the key it replaces. */
    public function retire(Request $request): JsonResponse
    {
        $call = AgentCall::of($request);

        if ($call === null) {
            return AgentResponse::unauthorized();
        }

        try {
            $retired = app(PairedConsoles::class)->retire($call->console->keyId);
        } catch (Throwable) {
            Log::info('ops-agent refused a key retirement: paired consoles unavailable');

            return AgentResponse::unavailable();
        }

        if ($retired !== null) {
            $this->audit->recordAgentCall(
                AuditAction::AgentConsoleKeyRetired,
                $call->console->keyId,
                $call->operator,
                self::Scope,
                $retired,
                [],
                AuditStatus::Succeeded,
            );
        }

        return AgentResponse::ok(['retired' => $retired]);
    }

    /** The calling key (K) stops being trusted, with its successor or predecessor. */
    public function unpair(Request $request): JsonResponse
    {
        $call = AgentCall::of($request);

        if ($call === null) {
            return AgentResponse::unauthorized();
        }

        try {
            $removed = app(PairedConsoles::class)->remove($call->console->keyId);
        } catch (Throwable) {
            Log::info('ops-agent refused an unpairing: paired consoles unavailable');

            return AgentResponse::unavailable();
        }

        $this->audit->recordAgentCall(
            AuditAction::AgentUnpaired,
            $call->console->keyId,
            $call->operator,
            self::Scope,
            $call->console->keyId,
            ['removed' => $removed],
            AuditStatus::Succeeded,
        );

        return AgentResponse::ok(['unpaired' => $removed]);
    }

    /**
     * @return array{key_id: string, public_key: string}
     */
    private function memberKey(): array
    {
        $own = app(AppKeys::class)->current() ?? throw new RuntimeException('This app has no signing key.');

        return ['key_id' => $own->keyId(), 'public_key' => $own->publicKeyBase64()];
    }

    private function refusePairing(PairingRequest $p, string $reason): void
    {
        $this->audit->recordAgentCall(
            AuditAction::AgentPairRefused,
            $p->keyId,
            $p->operator,
            self::Scope,
            $p->keyId,
            ['reason' => $reason],
            AuditStatus::Refused,
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function recordRotation(AgentCall $call, ?string $target, array $details, AuditStatus $status): void
    {
        $this->audit->recordAgentCall(
            AuditAction::AgentConsoleKeyRotated,
            $call->console->keyId,
            $call->operator,
            self::Scope,
            $target,
            $details,
            $status,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function body(Request $request): array
    {
        $content = $request->getContent();

        if ($content === '') {
            return [];
        }

        $decoded = json_decode($content, true, 8);

        return is_array($decoded) ? $decoded : [];
    }
}
