<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

/**
 * The stream wrapper behind ops-commit-fence://: hands each DrainHeartbeat
 * stamp to its CommitFence. Nothing touches the filesystem. The snake_case
 * method names are the ones PHP calls on a stream wrapper.
 *
 * @internal
 */
final class CommitFenceStream
{
    /** @var resource|null set by PHP */
    public $context;

    private string $id = '';

    public static function register(): void
    {
        if (! in_array(CommitFence::Protocol, stream_get_wrappers(), true)) {
            stream_wrapper_register(CommitFence::Protocol, self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->id = self::idOf($path);

        return true;
    }

    public function stream_write(string $data): int
    {
        $stamp = json_decode($data, true);
        $phase = is_array($stamp) ? ($stamp['phase'] ?? null) : null;

        if (is_string($phase)) {
            CommitFence::observe($this->id, $phase);
        }

        return strlen($data);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void {}

    public function rename(string $from, string $to): bool
    {
        return true;
    }

    public function unlink(string $path): bool
    {
        return true;
    }

    /** Nothing exists behind the wrapper. */
    public function url_stat(string $path, int $flags): false
    {
        return false;
    }

    /** ops-commit-fence://<id>.drain-alive.json.tmp → <id> */
    private static function idOf(string $path): string
    {
        $rest = substr($path, strlen(CommitFence::Protocol.'://'));

        return explode('.', $rest, 2)[0];
    }
}
