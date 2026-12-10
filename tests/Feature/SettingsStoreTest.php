<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Settings\DatabaseSettingsStore;
use LaravelAwsOps\Settings\Setting;

beforeEach(function (): void {
    $this->migrateSettingsTable();
    $this->store = app(SettingsStore::class);
});

it('round-trips a value', function (): void {
    $this->store->set('github.token', 'ghp_example_value');

    expect($this->store->get('github.token'))->toBe('ghp_example_value')
        ->and($this->store->get('missing.key'))->toBeNull();
});

it('encrypts values at rest', function (): void {
    $this->store->set('github.token', 'ghp_example_value');

    $raw = DB::table('ops_settings')->where('key', 'github.token')->value('value');

    expect($raw)->toBeString()
        ->not->toContain('ghp_example_value')
        ->and(Crypt::decryptString($raw))->toBe('ghp_example_value');
});

it('overwrites in place', function (): void {
    $this->store->set('github.token', 'first');
    $this->store->set('github.token', 'second');

    expect(DB::table('ops_settings')->where('key', 'github.token')->count())->toBe(1)
        ->and($this->store->get('github.token'))->toBe('second');
});

it('removes the row on forget', function (): void {
    $this->store->set('github.token', 'ghp_example_value');
    $this->store->forget('github.token');
    $this->store->forget('never.set');

    expect($this->store->get('github.token'))->toBeNull()
        ->and(DB::table('ops_settings')->where('key', 'github.token')->count())->toBe(0);
});

it('is binary-safe', function (): void {
    $bytes = random_bytes(64);

    $this->store->set('agent.key', $bytes);

    expect($this->store->get('agent.key'))->toBe($bytes);
});

it('honours a configured table name', function (): void {
    config(['ops.tables.settings' => 'custom_ops_settings']);
    (require $this->migrationPath())->up();

    $this->store->set('github.token', 'ghp_example_value');

    expect($this->store->get('github.token'))->toBe('ghp_example_value')
        ->and(DB::table('custom_ops_settings')->where('key', 'github.token')->count())->toBe(1)
        ->and(Schema::hasTable('ops_settings'))->toBeTrue()
        ->and(DB::table('ops_settings')->count())->toBe(0);
});

it('rejects invalid keys without echoing the value', function (): void {
    foreach (['', ' leading', 'has space', str_repeat('a', 192), "github.token\n", str_repeat('a', 191)."\n", 'GitHub.Token', 'A'] as $key) {
        expect(fn () => $this->store->set($key, 'value'))->toThrow(InvalidArgumentException::class);
    }

    try {
        $this->store->set('', 'secret-value-xyz');
        $this->fail('An empty key was accepted.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->not->toContain('secret-value-xyz');
    }
});

it('rejects upper-case keys on every method', function (): void {
    $calls = [
        'set' => fn () => $this->store->set('GitHub.Token', 'upper-case-secret-value'),
        'get' => fn () => $this->store->get('GitHub.Token'),
        'forget' => fn () => $this->store->forget('GitHub.Token'),
    ];

    foreach ($calls as $method => $call) {
        try {
            $call();
            $this->fail("{$method}() accepted an upper-case key.");
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toContain('lower-case')
                ->not->toContain('upper-case-secret-value');
        }
    }

    expect(DB::table('ops_settings')->count())->toBe(0);

    $this->store->set('github.token', 'ghp_example_value');

    expect($this->store->get('github.token'))->toBe('ghp_example_value');
});

it('accepts the longest valid key', function (): void {
    $key = str_repeat('a', 191);

    $this->store->set($key, 'value');

    expect($this->store->get($key))->toBe('value');
});

it('fails loudly on tampered ciphertext', function (): void {
    $this->store->set('github.token', 'ghp_example_value');
    DB::table('ops_settings')->where('key', 'github.token')->update(['value' => 'garbage']);

    expect(fn () => $this->store->get('github.token'))->toThrow(DecryptException::class);
});

it('marks the value as sensitive', function (): void {
    $parameter = (new ReflectionMethod(DatabaseSettingsStore::class, 'set'))->getParameters()[1];

    expect($parameter->getName())->toBe('value')
        ->and($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});

it('never serialises the value', function (): void {
    $this->store->set('github.token', 'ghp_example_value');

    $array = Setting::query()->firstOrFail()->toArray();

    expect($array)->not->toHaveKey('value')
        ->and((string) json_encode($array))->not->toContain('ghp_example_value');
});
