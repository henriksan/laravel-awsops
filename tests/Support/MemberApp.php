<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;
use Illuminate\Http\Client\Request;
use LaravelAwsOps\Agent\PairedConsole;
use LaravelAwsOps\Agent\PairedConsoles;
use LaravelAwsOps\Agent\PairingCodes;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use RuntimeException;

/**
 * One member app played inside the test app: its own settings (key pair,
 * paired consoles, pairing code) on its own host. InteractsWithFleet
 * replays requests to $host into the test app with these settings.
 */
final class MemberApp
{
    public readonly ArraySettingsStore $settings;

    /**
     * Receives and returns [content, status, headers] before the answer goes back.
     *
     * @var (Closure(array{0: string, 1: int, 2: array<string, mixed>}, Request): array{0: string, 1: int, 2: array<string, mixed>})|null
     */
    public ?Closure $tamper = null;

    /**
     * Sees the final [content, status, headers] and the request.
     *
     * @var (Closure(array{0: string, 1: int, 2: array<string, mixed>}, Request): void)|null
     */
    public ?Closure $observe = null;

    public bool $unreachable = false;

    /** How many of the next requests fail to connect, before $unreachable is consulted. */
    public int $failFirst = 0;

    /** @var list<array<string, mixed>> the request options of every request asked of this member, in order */
    public array $options = [];

    /** @var list<string> every path asked of this member, in order */
    public array $paths = [];

    /**
     * Config this member answers under (its own ops.apm.*, ops.agent.*):
     * set around each replayed request, the console's restored after.
     *
     * @var array<string, mixed>
     */
    public array $config = [];

    public function __construct(public readonly string $host)
    {
        $this->settings = new ArraySettingsStore;
        $this->keys()->create();
    }

    public function keys(): AppKeys
    {
        return new AppKeys($this->settings);
    }

    public function key(): KeyPair
    {
        return $this->keys()->current() ?? throw new RuntimeException('The member has no key pair.');
    }

    public function paired(): PairedConsoles
    {
        return new PairedConsoles($this->settings, app('cache'));
    }

    public function codes(): PairingCodes
    {
        return new PairingCodes($this->settings, app('cache'));
    }

    /** A one-time pairing code on this member, as ops:pair prints it. */
    public function issueCode(): string
    {
        return $this->codes()->issue()->code;
    }

    /** Pair this console key on the member, as a successful v1/pair does. */
    public function trust(KeyPair $console): PairedConsole
    {
        return $this->paired()->add($console->publicKey, 'Test console', null);
    }

    /** As ops:keys --rotate on the member: it answers with a new key. */
    public function rotateOwnKey(): KeyPair
    {
        return $this->keys()->rotate();
    }
}
