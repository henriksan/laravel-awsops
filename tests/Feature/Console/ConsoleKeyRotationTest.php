<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Agent\PairedConsole;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Fleet\AppStatus;
use LaravelAwsOps\Fleet\ConsoleKeyRotation;
use LaravelAwsOps\Fleet\FleetClient;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Security\StepUp;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use LaravelAwsOps\Tests\Support\ArraySettingsStore;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use LaravelAwsOps\Tests\Support\MemberApp;

uses(InteractsWithFleet::class);

beforeEach(function (): void {
    $this->old = $this->bootFleet();
    $this->user = $this->actingAsVerifiedOperator(['infra_ops.view', 'infra_ops.fleet']);
    $this->steppedUp($this->user);

    $this->a = $this->member('a.test');
    $this->b = $this->member('b.test');
    $this->alpha = $this->registerApp($this->a, 'alpha');
    $this->beta = $this->registerApp($this->b, 'beta');

    $this->keys = app(AppKeys::class);
    $this->rotation = app(ConsoleKeyRotation::class);
});

/** @return list<string> the console key ids a member trusts, sorted */
$pairedIds = static function (MemberApp $member): array {
    $ids = array_map(static fn (PairedConsole $console): string => $console->keyId, $member->paired()->all());
    sort($ids);

    return $ids;
};

$sorted = static function (string ...$ids): array {
    sort($ids);

    return $ids;
};

$rows = static fn (AuditAction $action) => AuditEntry::query()->where('action', $action->value)->orderBy('id')->get();

/** The HTTP status a member answers a request signed with $key. */
$statusWith = static function (KeyPair $key, MemberApp $member): int {
    $store = new ArraySettingsStore;
    $store->set(AppKeys::SettingKey, $key->exportSecretKey());

    try {
        return (new AgentClient(new AppKeys($store)))->send("https://{$member->host}", $member->key()->publicKeyBase64(), 'GET', 'v1/health')->status;
    } catch (UntrustedAgentResponse $e) {
        return $e->status;
    }
};

it('rotates across every member, trusting both keys while it does', function () use ($pairedIds, $sorted, $statusWith): void {
    $during = [];

    foreach ([$this->a, $this->b] as $member) {
        $member->observe = static function (array $answer, ClientRequest $request) use ($member, $pairedIds, &$during): void {
            if (str_ends_with($request->url(), '/v1/pairing/rotate')) {
                $during[$member->host] = $pairedIds($member);
            }
        };
    }

    $result = $this->rotation->rotate();
    $new = $this->keys->current();

    expect($result->status)->toBe(AuditStatus::Succeeded)
        ->and($result->message)->toBe("Rotated the console key: new fingerprint {$new->keyId()}. 2 app(s) now trust only the new key.")
        ->and($new->keyId())->not->toBe($this->old->keyId())
        ->and($during)->toBe([
            'a.test' => $sorted($this->old->keyId(), $new->keyId()),
            'b.test' => $sorted($this->old->keyId(), $new->keyId()),
        ])
        ->and($pairedIds($this->a))->toBe([$new->keyId()])
        ->and($pairedIds($this->b))->toBe([$new->keyId()])
        ->and($this->keys->pending())->toBeNull()
        ->and($this->keys->retiringKeyId())->toBeNull();

    $reply = app(FleetClient::class)->send($this->alpha, Scope::Read, 'GET', 'v1/health');
    expect($reply->status)->toBe(200)
        ->and($statusWith($this->old, $this->a))->toBe(401)
        ->and($statusWith($this->old, $this->b))->toBe(401);
});

it('audits the rotation on both sides', function () use ($rows): void {
    $this->rotation->rotate();

    $console = $rows(AuditAction::FleetConsoleKeyRotated);
    expect($console)->toHaveCount(1)
        ->and($console[0]->status)->toBe('succeeded')
        ->and($console[0]->finished_at)->not->toBeNull()
        ->and($console[0]->step_up_method)->toBe('totp')
        ->and($console[0]->details['from_key_id'])->toBe($this->old->keyId())
        ->and($console[0]->details['phase'])->toBe('start')
        ->and($console[0]->details['apps'])->toBe(['alpha', 'beta'])
        ->and($console[0]->details['skipped'])->toBe([]);

    // Every member shares the test database: one row per member.
    $rotated = $rows(AuditAction::AgentConsoleKeyRotated);
    $retired = $rows(AuditAction::AgentConsoleKeyRetired);
    expect($rotated)->toHaveCount(2)
        ->and($rotated->pluck('status')->unique()->all())->toBe(['succeeded'])
        ->and($retired)->toHaveCount(2)
        ->and($retired->pluck('target')->unique()->all())->toBe([$this->old->keyId()]);

    $stored = (string) json_encode(AuditEntry::query()->get()->map->getAttributes()->all());
    expect($stored)->not->toContain($this->old->exportSecretKey())
        ->not->toContain($this->keys->current()->exportSecretKey());
});

it('keeps the old key when a member does not accept the new one, and resumes later', function () use ($pairedIds, $sorted): void {
    $this->b->unreachable = true;

    $first = $this->rotation->rotate();
    $pending = $this->keys->pending();

    expect($first->status)->toBe(AuditStatus::Failed)
        ->and($first->message)->toStartWith('Not rotated yet: beta did not accept the new key (beta: unreachable).')
        ->and($first->message)->not->toContain('alpha')
        ->and($this->keys->current()->keyId())->toBe($this->old->keyId())
        ->and($pending)->not->toBeNull()
        ->and($pairedIds($this->a))->toBe($sorted($this->old->keyId(), $pending->keyId()))
        ->and($pairedIds($this->b))->toBe([$this->old->keyId()]);

    $this->b->unreachable = false;
    $this->steppedUp($this->user);

    $second = $this->rotation->rotate();

    expect($second->status)->toBe(AuditStatus::Succeeded)
        ->and($this->keys->current()->keyId())->toBe($pending->keyId())
        ->and($pairedIds($this->a))->toBe([$pending->keyId()])
        ->and($pairedIds($this->b))->toBe([$pending->keyId()])
        ->and($this->keys->pending())->toBeNull()
        ->and(AuditEntry::query()->where('action', AuditAction::FleetConsoleKeyRotated->value)->pluck('details')->pluck('phase')->all())->toBe(['start', 'resume']);
});

it('finishes dropping the old key on a later rotation when a member missed it', function () use ($pairedIds, $sorted): void {
    $beta = $this->b;
    $snapshot = null;
    $failed = false;

    // Beta's retire fails once with a 500 and changes nothing there.
    $beta->tamper = static function (array $answer, ClientRequest $request) use ($beta, &$snapshot, &$failed): array {
        if (str_ends_with($request->url(), '/v1/pairing/rotate')) {
            $snapshot = $beta->settings->get(PairedConsoles::SettingKey);
        }

        if (str_ends_with($request->url(), '/v1/pairing/retire') && ! $failed) {
            $failed = true;
            $beta->settings->set(PairedConsoles::SettingKey, (string) $snapshot);

            return ['{"state":"error"}', 500, ['Content-Type' => ['application/json']]];
        }

        return $answer;
    };

    $first = $this->rotation->rotate();
    $new = $this->keys->current();

    expect($first->status)->toBe(AuditStatus::Failed)
        ->and($first->message)->toContain('still trust the old key')
        ->and($first->message)->toContain("The key {$new->keyId()} is in use. beta still trust")
        ->and($new->keyId())->not->toBe($this->old->keyId())
        ->and($this->keys->retiringKeyId())->toBe($this->old->keyId())
        ->and($pairedIds($this->a))->toBe([$new->keyId()])
        ->and($pairedIds($this->b))->toBe($sorted($this->old->keyId(), $new->keyId()));

    $this->steppedUp($this->user);
    $second = $this->rotation->rotate();

    expect($second->status)->toBe(AuditStatus::Succeeded)
        ->and($second->message)->toBe("Finished the earlier rotation: every app now trusts only {$new->keyId()}. Rotate again for a new key.")
        ->and($this->keys->current()->keyId())->toBe($new->keyId())
        ->and($this->keys->retiringKeyId())->toBeNull()
        ->and($pairedIds($this->b))->toBe([$new->keyId()])
        ->and(AuditEntry::query()->where('action', AuditAction::FleetConsoleKeyRotated->value)->orderBy('id')->get()->pluck('details')->pluck('phase')->all())->toBe(['start', 'retire']);
});

it('stops at a member that would trust three keys', function (): void {
    // Alpha answers first; from then on the replayed app's config holds an
    // extra console key, so beta would trust three.
    $extra = KeyPair::generate();
    $this->a->observe = static function () use ($extra): void {
        config(['ops.agent.consoles' => [['public_key' => $extra->publicKeyBase64(), 'scopes' => ['read']]]]);
    };

    $result = $this->rotation->rotate();

    expect($result->status)->toBe(AuditStatus::Failed)
        ->and($result->message)->toStartWith('Not rotated yet: beta did not accept the new key (beta: status 409).')
        ->and($this->keys->current()->keyId())->toBe($this->old->keyId())
        ->and($this->keys->pending())->not->toBeNull();
});

it('skips untrusted apps and names them', function (): void {
    $this->beta->update(['status' => AppStatus::Untrusted]);

    $result = $this->rotation->rotate();

    expect($result->status)->toBe(AuditStatus::Succeeded)
        ->and($result->message)->toContain('1 app(s) now trust only the new key.')
        ->and($result->message)->toEndWith(' Skipped (untrusted): beta.')
        ->and($this->b->paths)->toBe([])
        ->and(AuditEntry::query()->where('action', AuditAction::FleetConsoleKeyRotated->value)->sole()->details['skipped'])->toBe(['beta']);
});

it('rotates at once with no app to tell', function (): void {
    OpsApp::query()->delete();

    $result = $this->rotation->rotate();

    expect($result->status)->toBe(AuditStatus::Succeeded)
        ->and($result->message)->toContain('0 app(s) now trust only the new key.')
        ->and($this->keys->current()->keyId())->not->toBe($this->old->keyId())
        ->and($this->keys->pending())->toBeNull()
        ->and($this->keys->retiringKeyId())->toBeNull();

    Http::assertNothingSent();
});

it('refuses without a step-up or the Fleet permission and changes nothing', function (string $case) use ($rows): void {
    if ($case === 'no step-up') {
        $this->withSession([StepUp::SessionKey => null]);
    } else {
        $viewer = $this->actingAsVerifiedOperator(['infra_ops.view'], email: 'viewer@example.test');
        $this->steppedUp($viewer);
    }

    $result = $this->rotation->rotate();

    expect($result->status)->toBe(AuditStatus::Refused)
        ->and($this->keys->current()->keyId())->toBe($this->old->keyId())
        ->and($this->keys->pending())->toBeNull()
        ->and($this->keys->retiringKeyId())->toBeNull();

    if ($case === 'no permission') {
        expect($result->message)->toContain('infra_ops.fleet');
    }

    Http::assertNothingSent();

    $refused = $rows(AuditAction::FleetConsoleKeyRotated);
    expect($refused)->toHaveCount(1)
        ->and($refused[0]->status)->toBe('refused');
})->with(['no step-up', 'no permission']);

it('marks a member untrusted when it answers with another key mid-rotation', function (): void {
    $this->b->rotateOwnKey();

    $first = $this->rotation->rotate();

    expect($first->status)->toBe(AuditStatus::Failed)
        ->and($first->message)->toContain('beta: answer not trusted: wrong key')
        ->and($this->beta->fresh()->status)->toBe(AppStatus::Untrusted)
        ->and($this->keys->current()->keyId())->toBe($this->old->keyId());

    $this->steppedUp($this->user);
    $second = $this->rotation->rotate();

    expect($second->status)->toBe(AuditStatus::Succeeded)
        ->and($second->message)->toEndWith(' Skipped (untrusted): beta.')
        ->and($this->keys->current()->keyId())->not->toBe($this->old->keyId());
});
