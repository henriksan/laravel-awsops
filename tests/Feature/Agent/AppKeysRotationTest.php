<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Signing\AppKeys;

beforeEach(function (): void {
    $this->rebootWith(agent: true);
    $this->migrateSettingsTable();
    $this->keys = app(AppKeys::class);
    $this->original = $this->keys->create();
});

it('keeps signing with the current key until the rotation completes', function (): void {
    $pending = $this->keys->beginRotation();

    expect($this->keys->pending()?->keyId())->toBe($pending->keyId())
        ->and($pending->keyId())->not->toBe($this->original->keyId())
        ->and($this->keys->current()?->keyId())->toBe($this->original->keyId())
        ->and($this->keys->beginRotation()->keyId())->toBe($pending->keyId());
});

it('promotes the pending key and remembers which key it replaces', function (): void {
    $pending = $this->keys->beginRotation();

    $current = $this->keys->completeRotation();

    expect($current->keyId())->toBe($pending->keyId())
        ->and($this->keys->current()?->keyId())->toBe($pending->keyId())
        ->and($this->keys->pending())->toBeNull()
        ->and($this->keys->retiringKeyId())->toBe($this->original->keyId());

    $this->keys->finishRetiring();

    expect($this->keys->retiringKeyId())->toBeNull();
});

it('recovers when the pending key is already current', function (): void {
    $pending = $this->keys->beginRotation();
    app(SettingsStore::class)->set(AppKeys::SettingKey, $pending->exportSecretKey());

    $current = $this->keys->completeRotation();

    expect($current->keyId())->toBe($pending->keyId())
        ->and($this->keys->pending())->toBeNull()
        ->and($this->keys->retiringKeyId())->toBeNull();
});

it('refuses to begin without a key and to complete without a pending key', function (): void {
    expect(fn () => $this->keys->completeRotation())->toThrow(LogicException::class);

    app(SettingsStore::class)->forget(AppKeys::SettingKey);

    expect(fn () => $this->keys->beginRotation())->toThrow(LogicException::class);
});

it('fails clearly on a corrupt pending key', function (): void {
    app(SettingsStore::class)->set(AppKeys::PendingSettingKey, 'bm90');

    try {
        $this->keys->pending();
        $this->fail('A corrupt pending key was accepted.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('signing.ed25519_pending_secret_key')
            ->not->toContain('bm90');
    }
});

it('clears the rotation state on an immediate rotate', function (): void {
    $this->keys->beginRotation();
    $this->keys->completeRotation();
    $this->keys->beginRotation();

    $this->keys->rotate();

    expect($this->keys->pending())->toBeNull()
        ->and($this->keys->retiringKeyId())->toBeNull();
});

it('never stores a pending secret in plain text', function (): void {
    $pending = $this->keys->beginRotation();

    $raw = (string) DB::table('ops_settings')->where('key', AppKeys::PendingSettingKey)->value('value');

    expect($raw)->not->toBe('')
        ->not->toContain($pending->exportSecretKey());
});
