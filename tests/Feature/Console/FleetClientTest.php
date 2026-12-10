<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditLog;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Fleet\FleetCallRefused;
use LaravelAwsOps\Fleet\FleetClient;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\AgentReply;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Signing\HttpMessageSignature;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->bootFleet();
    $this->m = $this->member();
    $this->app_ = $this->registerApp($this->m);
    $this->fleet = app(FleetClient::class);
});

/** Run $send and return what it throws. */
$thrown = static function (Closure $send): Throwable {
    try {
        $send();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Nothing was thrown.');
};

$untrustedRows = static fn (): int => AuditEntry::query()->where('action', AuditAction::FleetAppUntrusted->value)->count();

it('answers a trusted app and records when it was last seen', function (): void {
    $updatedAt = $this->app_->updated_at;
    $this->travel(5)->minutes();

    $reply = $this->fleet->send($this->app_, Scope::Read, 'GET', 'v1/health');

    $fresh = $this->app_->fresh();

    expect($reply)->toBeInstanceOf(AgentReply::class)
        ->and($reply->status)->toBe(200)
        ->and($reply->agentKeyId)->toBe($this->m->key()->keyId())
        ->and($fresh->last_seen_at)->not->toBeNull()
        ->and(abs($fresh->last_seen_at->getTimestamp() - now()->getTimestamp()))->toBeLessThanOrEqual(1)
        ->and($fresh->updated_at->getTimestamp())->toBe($updatedAt->getTimestamp())
        ->and($this->m->paths)->toBe(['/ops-agent/v1/health']);
});

it('marks the app untrusted when it answers with another key, and sends nothing to it afterwards', function () use ($thrown, $untrustedRows): void {
    $pinned = $this->m->key()->keyId();
    $this->m->rotateOwnKey();

    $e = $thrown(fn () => $this->fleet->send($this->app_, Scope::Read, 'GET', 'v1/health'));

    expect($e)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($e->reason)->toBe('wrong key');

    $fresh = $this->app_->fresh();
    expect($fresh->status)->toBe(AppStatus::Untrusted)
        ->and($fresh->untrusted_reason)->toBe('wrong key')
        ->and($untrustedRows())->toBe(1);

    $row = AuditEntry::query()->where('action', AuditAction::FleetAppUntrusted->value)->sole();
    expect($row->target)->toBe('portal')
        ->and($row->details['pinned_key_id'])->toBe($pinned)
        ->and($row->details['reason'])->toBe('wrong key');

    $again = $thrown(fn () => $this->fleet->send($this->app_, Scope::Read, 'GET', 'v1/health'));

    expect($again)->toBeInstanceOf(FleetCallRefused::class)
        ->and($again->reason)->toBe('untrusted')
        ->and($again->getMessage())->toBe('portal is untrusted: it answered with a key other than the one pinned at pairing. Calls to it are stopped; remove it and add it again to pair anew.');
    Http::assertSentCount(1);
});

it('marks the app untrusted on a signature that does not verify', function () use ($thrown): void {
    $this->m->tamper = static function (array $a): array {
        $member = (string) HttpMessageSignature::signatureMember($a[2]['signature'][0]);
        $bytes = (string) HttpMessageSignature::signatureBytes($member);
        $bytes[0] = chr(ord($bytes[0]) ^ 0x01);
        $a[2]['signature'] = [HttpMessageSignature::signatureHeader($bytes)];

        return $a;
    };

    $e = $thrown(fn () => $this->fleet->send($this->app_, Scope::Read, 'GET', 'v1/health'));

    expect($e)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($e->reason)->toBe('bad signature')
        ->and($this->app_->fresh()->status)->toBe(AppStatus::Untrusted)
        ->and($this->app_->fresh()->untrusted_reason)->toBe('bad signature');
});

it('keeps the app trusted on unsigned, stale or unreachable answers', function () use ($thrown, $untrustedRows): void {
    $this->m->tamper = static function (array $a): array {
        unset($a[2]['signature'], $a[2]['signature-input']);

        return $a;
    };

    $e = $thrown(fn () => $this->fleet->send($this->app_, Scope::Read, 'GET', 'v1/health'));
    expect($e)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($e->reason)->toBe('unsigned')
        ->and($this->app_->fresh()->status)->toBe(AppStatus::Trusted);

    $key = $this->m->key();
    $this->m->tamper = static function (array $a, ClientRequest $request) use ($key): array {
        $member = (string) HttpMessageSignature::signatureMember($request->header('Signature')[0]);
        $signed = HttpMessageSignature::signResponse($key, $a[1], $a[0], $member, now()->getTimestamp() - 120);
        $a[2]['content-digest'] = [$signed['Content-Digest']];
        $a[2]['signature-input'] = [$signed['Signature-Input']];
        $a[2]['signature'] = [$signed['Signature']];

        return $a;
    };

    $e = $thrown(fn () => $this->fleet->send($this->app_, Scope::Read, 'GET', 'v1/health'));
    expect($e)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($e->reason)->toBe('stale')
        ->and($this->app_->fresh()->status)->toBe(AppStatus::Trusted);

    $this->m->tamper = null;
    $this->m->unreachable = true;

    $e = $thrown(fn () => $this->fleet->send($this->app_, Scope::Read, 'GET', 'v1/health'));
    expect($e)->toBeInstanceOf(ConnectionException::class)
        ->and($this->app_->fresh()->status)->toBe(AppStatus::Trusted)
        ->and($this->app_->fresh()->untrusted_reason)->toBeNull()
        ->and($untrustedRows())->toBe(0);
});

it('refuses before sending', function () use ($thrown): void {
    $other = $this->registerApp($this->member('other.test'), 'other');
    $other->forceFill(['status' => AppStatus::Untrusted])->save();

    $stale = $this->registerApp($this->member('gone.test'), 'gone');
    OpsApp::query()->whereKey($stale->id)->delete();

    $cases = [
        'untrusted' => fn () => $this->fleet->send($other, Scope::Read, 'GET', 'v1/health'),
        'scope not granted' => fn () => $this->fleet->send($this->app_, Scope::ActArtisan, 'POST', 'v1/artisan', json: []),
        'self' => fn () => $this->fleet->send(new OpsApp(['key' => OpsApp::SelfKey]), Scope::Read, 'GET', 'v1/health'),
        'removed' => fn () => $this->fleet->send($stale, Scope::Read, 'GET', 'v1/health'),
    ];

    foreach ($cases as $reason => $send) {
        $e = $thrown($send);

        expect($e)->toBeInstanceOf(FleetCallRefused::class)
            ->and($e->reason)->toBe($reason);
    }

    Http::assertNothingSent();
});

it('reads the status fresh, not from the instance it is given', function () use ($thrown): void {
    $instance = OpsApp::query()->findOrFail($this->app_->id);
    expect($instance->isTrusted())->toBeTrue();

    OpsApp::query()->whereKey($instance->id)->update(['status' => AppStatus::Untrusted->value]);

    $e = $thrown(fn () => $this->fleet->send($instance, Scope::Read, 'GET', 'v1/health'));

    expect($e)->toBeInstanceOf(FleetCallRefused::class)
        ->and($e->reason)->toBe('untrusted');
    Http::assertNothingSent();
});

it('refuses plain http outside the local environment', function (string $environment) use ($thrown): void {
    $plain = $this->registerApp($this->member('plain.test'), 'plain', scheme: 'http');

    if ($environment !== 'testing') {
        $this->app->detectEnvironment(static fn (): string => $environment);
    }

    try {
        expect(app()->environment())->toBe($environment);

        $e = $thrown(fn () => $this->fleet->send($plain, Scope::Read, 'GET', 'v1/health'));

        expect($e)->toBeInstanceOf(FleetCallRefused::class)
            ->and($e->reason)->toBe('insecure url');
        Http::assertNothingSent();
    } finally {
        // Teardown migrations would ask for confirmation in production.
        $this->app->detectEnvironment(static fn (): string => 'testing');
    }
})->with(['testing', 'production']);

it('allows plain http in the local environment', function (): void {
    $this->app->detectEnvironment(static fn (): string => 'local');
    $plain = $this->registerApp($this->member('plain.test'), 'plain', scheme: 'http');

    $reply = $this->fleet->send($plain, Scope::Read, 'GET', 'v1/health');

    expect($reply->status)->toBe(200);
});

it('sends unscoped only to the pairing routes', function (): void {
    expect(fn () => $this->fleet->send($this->app_, null, 'GET', 'v1/health'))
        ->toThrow(InvalidArgumentException::class, 'Only v1/pairing/ routes are sent without a scope.');
    Http::assertNothingSent();

    // A POST must name its operator.
    $reply = $this->fleet->send($this->app_, null, 'POST', 'v1/pairing/unpair', json: [], operator: 'Ops One');

    expect($reply->status)->toBe(200)
        ->and($this->m->paths)->toBe(['/ops-agent/v1/pairing/unpair']);
});

it('audits the mismatch once', function () use ($thrown, $untrustedRows): void {
    $instance = OpsApp::query()->findOrFail($this->app_->id);
    $first = new FleetClient(app(AgentClient::class), app(AuditLog::class));
    $second = new FleetClient(app(AgentClient::class), app(AuditLog::class));
    $this->m->rotateOwnKey();

    // While the first call waits for its answer, the second call reads the
    // app as trusted too, gets its own mismatch and marks it first.
    $inner = null;
    $this->m->observe = function () use (&$inner, $second, $instance, $thrown): void {
        if ($inner !== null) {
            return;
        }

        $inner = false;
        $inner = $thrown(fn () => $second->send($instance, Scope::Read, 'GET', 'v1/health'));
    };

    $outer = $thrown(fn () => $first->send($instance, Scope::Read, 'GET', 'v1/health'));

    expect($outer)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($outer->reason)->toBe('wrong key')
        ->and($inner)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($inner->reason)->toBe('wrong key')
        ->and($this->app_->fresh()->status)->toBe(AppStatus::Untrusted)
        ->and($untrustedRows())->toBe(1);
    Http::assertSentCount(2);
});

/*
 * Transport: prepare and complete.
 */

it('refuses in prepare() as send() does, and sends nothing', function () use ($thrown): void {
    $other = $this->registerApp($this->member('other.test'), 'other');
    $other->forceFill(['status' => AppStatus::Untrusted])->save();

    $stale = $this->registerApp($this->member('gone.test'), 'gone');
    OpsApp::query()->whereKey($stale->id)->delete();

    $plain = $this->registerApp($this->member('plain.test'), 'plain', scheme: 'http');

    $cases = [
        'untrusted' => fn () => $this->fleet->prepare($other, Scope::Read, 'GET', 'v1/health'),
        'scope not granted' => fn () => $this->fleet->prepare($this->app_, Scope::ActArtisan, 'POST', 'v1/artisan', json: []),
        'self' => fn () => $this->fleet->prepare(new OpsApp(['key' => OpsApp::SelfKey]), Scope::Read, 'GET', 'v1/health'),
        'removed' => fn () => $this->fleet->prepare($stale, Scope::Read, 'GET', 'v1/health'),
        'insecure url' => fn () => $this->fleet->prepare($plain, Scope::Read, 'GET', 'v1/health'),
    ];

    foreach ($cases as $reason => $prepare) {
        $e = $thrown($prepare);
        $viaSend = $thrown(fn () => $this->fleet->send(...match ($reason) {
            'untrusted' => [$other, Scope::Read, 'GET', 'v1/health'],
            'scope not granted' => [$this->app_, Scope::ActArtisan, 'POST', 'v1/artisan', [], []],
            'self' => [new OpsApp(['key' => OpsApp::SelfKey]), Scope::Read, 'GET', 'v1/health'],
            'removed' => [$stale, Scope::Read, 'GET', 'v1/health'],
            'insecure url' => [$plain, Scope::Read, 'GET', 'v1/health'],
        }));

        expect($e)->toBeInstanceOf(FleetCallRefused::class)
            ->and($e->reason)->toBe($reason)
            ->and($viaSend)->toBeInstanceOf(FleetCallRefused::class)
            ->and($viaSend->reason)->toBe($reason);
    }

    Http::assertNothingSent();
});

it('marks the app untrusted in complete() on a WrongKey answer, audits once and rethrows', function () use ($thrown, $untrustedRows): void {
    $this->m->rotateOwnKey();

    $call = $this->fleet->prepare($this->app_, Scope::Read, 'GET', 'v1/health');
    $response = app(AgentClient::class)->dispatch(Http::createPendingRequest(), $call->request, 2);

    $e = $thrown(fn () => $this->fleet->complete($call, $response));

    expect($e)->toBeInstanceOf(UntrustedAgentResponse::class)
        ->and($e->reason)->toBe(UntrustedAgentResponse::WrongKey)
        ->and($this->app_->fresh()->status)->toBe(AppStatus::Untrusted)
        ->and($untrustedRows())->toBe(1);

    // Completing the same answer again audits nothing more.
    $thrown(fn () => $this->fleet->complete($call, $response));
    expect($untrustedRows())->toBe(1);
});

it('records last_seen_at in complete() on a verified answer and leaves updated_at', function (): void {
    $updatedAt = $this->app_->updated_at;
    $this->travel(5)->minutes();

    $call = $this->fleet->prepare($this->app_, Scope::Read, 'GET', 'v1/health');
    $response = app(AgentClient::class)->dispatch(Http::createPendingRequest(), $call->request, 2);
    $reply = $this->fleet->complete($call, $response);

    $fresh = $this->app_->fresh();

    expect($reply->status)->toBe(200)
        ->and($call->app->id)->toBe($this->app_->id)
        ->and($fresh->last_seen_at)->not->toBeNull()
        ->and(abs($fresh->last_seen_at->getTimestamp() - now()->getTimestamp()))->toBeLessThanOrEqual(1)
        ->and($fresh->updated_at->getTimestamp())->toBe($updatedAt->getTimestamp());
});

it('rethrows a ConnectionException in complete() and changes nothing', function () use ($thrown): void {
    $call = $this->fleet->prepare($this->app_, Scope::Read, 'GET', 'v1/health');
    $failure = new ConnectionException('cURL error 28: timed out');

    $e = $thrown(fn () => $this->fleet->complete($call, $failure));

    $fresh = $this->app_->fresh();

    expect($e)->toBe($failure)
        ->and($fresh->status)->toBe(AppStatus::Trusted)
        ->and($fresh->last_seen_at)->toBeNull();
    Http::assertNothingSent();
});

it('sends the step-up claim and the timeout through send()', function (): void {
    $app = $this->registerApp($this->member('acts.test'), 'acts', ['read', 'act:cache']);
    $member = $this->member('acts.test');
    $claim = 'totp:'.(now()->getTimestamp() - 5);
    $seen = null;
    $member->observe = static function (array $answer, ClientRequest $request) use (&$seen): void {
        $seen = $request->header('Ops-Step-Up');
    };

    $reply = $this->fleet->send($app, Scope::ActCache, 'POST', 'v1/cache/forget', json: ['key' => 'x'], operator: 'Ann', stepUp: $claim, timeout: 2);

    expect($seen)->toBe([$claim])
        ->and($reply)->toBeInstanceOf(AgentReply::class)
        ->and($member->options)->toHaveCount(1)
        ->and($member->options[0]['timeout'])->toBe(2)
        ->and($member->options[0]['connect_timeout'])->toBe(2);
});
