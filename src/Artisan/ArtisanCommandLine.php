<?php

declare(strict_types=1);

namespace LaravelAwsOps\Artisan;

use Illuminate\Contracts\Console\Kernel;

/**
 * A command line typed on the Artisan page, or sent by a console to this
 * app's agent, checked before it is queued and again before it runs: split
 * on whitespace only (no shell ever sees it), a name on the caller's
 * allow-list (ops.console.artisan.allowed for the page,
 * ops.agent.artisan.allowed for the agent) that this app registers, and
 * never one on Refused (wipes or rolls back data, changes the app key, takes
 * the app down, waits for input or never ends), even when allow-listed.
 */
final readonly class ArtisanCommandLine
{
    /** @var list<string> */
    public const array Refused = [
        'db:wipe', 'migrate:fresh', 'migrate:reset', 'migrate:refresh', 'migrate:rollback', 'db:seed',
        'tinker', 'down', 'key:generate', 'db', 'serve', 'octane:start', 'horizon', 'queue:work', 'queue:listen',
        'schedule:work', 'nightowl:agent', 'nightwatch:agent',
    ];

    public const string ConsoleAllowList = 'ops.console.artisan.allowed';

    public const string AgentAllowList = 'ops.agent.artisan.allowed';

    /** @var list<string> */
    public const array AllowLists = [self::ConsoleAllowList, self::AgentAllowList];

    /** The run table's command_line column. */
    public const int MaxLength = 1000;

    /**
     * @param  list<string>  $arguments  after the command name
     */
    private function __construct(public string $command, public array $arguments) {}

    /**
     * The checked command, or a message for the operator saying why not.
     *
     * @param  string  $allowList  one of AllowLists: the config key naming the allowed commands
     */
    public static function parse(string $line, string $allowList = self::ConsoleAllowList): self|string
    {
        if (! in_array($allowList, self::AllowLists, true)) {
            return 'Not allowed: unknown allow-list.';
        }

        $stripped = preg_replace('/^\s*(php\s+)?artisan(\s+|$)/', '', $line) ?? '';
        $parts = preg_split('/\s+/', trim($stripped), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return 'Type a command, e.g. migrate:status.';
        }

        $command = array_shift($parts);

        if (preg_match('/^[a-z][a-z0-9:_-]*$/', $command) !== 1) {
            return 'Not an artisan command name.';
        }
        if (in_array($command, self::Refused, true)) {
            return "Refused: {$command} wipes or rolls back data, or is interactive or long-running.";
        }
        if (! in_array($command, self::allowed($allowList), true)) {
            return "Not allowed: {$command} is not on {$allowList}.";
        }
        if (! array_key_exists($command, app(Kernel::class)->all())) {
            return "No such command: {$command}";
        }

        $parsed = new self($command, $parts);

        if (mb_strlen($parsed->display()) > self::MaxLength) {
            return 'The command line is too long.';
        }

        return $parsed;
    }

    /**
     * Exact command names from that allow-list (ops.console.artisan.allowed
     * by default); anything that is not a non-empty string is ignored, and
     * a list not in AllowLists allows nothing.
     *
     * @return list<string>
     */
    public static function allowed(string $allowList = self::ConsoleAllowList): array
    {
        if (! in_array($allowList, self::AllowLists, true)) {
            return [];
        }

        $allowed = config($allowList);

        if (! is_array($allowed)) {
            return [];
        }

        return array_values(array_filter($allowed, static fn (mixed $name): bool => is_string($name) && $name !== ''));
    }

    /**
     * The process's arguments, one per element, for Process::path(base_path()).
     *
     * @return list<string>
     */
    public function argv(): array
    {
        return [PHP_BINARY, 'artisan', $this->command, ...$this->arguments, '--no-interaction'];
    }

    public function display(): string
    {
        return trim($this->command.' '.implode(' ', $this->arguments));
    }
}
