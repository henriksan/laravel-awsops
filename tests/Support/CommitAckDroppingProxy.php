<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use RuntimeException;

/**
 * A forked TCP proxy in front of PostgreSQL that injects one network fault
 * into pdo_pgsql's simple-query protocol:
 *
 *  - dropOn COMMIT: the COMMIT is forwarded, the server's reply is read and
 *    discarded, and both sockets are closed. PostgreSQL has committed; the
 *    client sees the connection die with no acknowledgement.
 *  - dropOn BEGIN: both sockets are closed without forwarding the BEGIN, so
 *    nothing of the batch reached the server.
 *
 * Each fault fires at most $drops times; after that the proxy relays
 * transparently. Connections are served one after another (the writer opens
 * one at a time). The child reports its counts through a temp JSON file and
 * only ever leaves by SIGKILL, so no destructor of the test process runs in
 * it and the parent's PostgreSQL sockets stay open. Requires sslmode=disable
 * on the client: an encrypted stream cannot be matched.
 */
final class CommitAckDroppingProxy
{
    private const string CommitFrame = "Q\x00\x00\x00\x0bCOMMIT\x00";

    private const string BeginFrame = "Q\x00\x00\x00\x0aBEGIN\x00";

    private const string ReadyForQuery = "Z\x00\x00\x00\x05";

    private const int Carry = 12;

    private bool $stopped = false;

    private function __construct(
        private readonly int $pid,
        private readonly int $port,
        private readonly string $reportFile,
    ) {}

    public static function start(string $upstreamHost, int $upstreamPort, string $dropOn = 'COMMIT', int $drops = 1): self
    {
        $frame = match ($dropOn) {
            'COMMIT' => self::CommitFrame,
            'BEGIN' => self::BeginFrame,
            default => throw new RuntimeException("Unsupported fault: {$dropOn}"),
        };

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($server === false) {
            throw new RuntimeException("The proxy could not listen: {$errstr}");
        }

        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        $reportFile = (string) tempnam(sys_get_temp_dir(), 'ops-pg-proxy-');
        file_put_contents($reportFile, json_encode(['connections' => 0, 'dropped' => 0]));

        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('The proxy could not fork.');
        }

        if ($pid === 0) {
            // The child never returns to PHPUnit.
            try {
                self::serve($server, $upstreamHost, $upstreamPort, $frame, $drops, $reportFile);
            } finally {
                posix_kill(getmypid(), SIGKILL);
            }
        }

        fclose($server);

        return new self($pid, $port, $reportFile);
    }

    public function port(): int
    {
        return $this->port;
    }

    /**
     * @return array{connections: int, dropped: int}
     */
    public function report(): array
    {
        $report = json_decode((string) @file_get_contents($this->reportFile), true);

        return [
            'connections' => (int) (is_array($report) ? ($report['connections'] ?? 0) : 0),
            'dropped' => (int) (is_array($report) ? ($report['dropped'] ?? 0) : 0),
        ];
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }

        $this->stopped = true;
        posix_kill($this->pid, SIGKILL);
        pcntl_waitpid($this->pid, $status);
        @unlink($this->reportFile);
    }

    /**
     * @param  resource  $server
     */
    private static function serve($server, string $host, int $port, string $frame, int $drops, string $reportFile): never
    {
        $counts = ['connections' => 0, 'dropped' => 0];

        while (true) {
            $client = @stream_socket_accept($server, 3600);

            if ($client === false) {
                continue;
            }

            $counts['connections']++;
            self::writeReport($reportFile, $counts);

            $upstream = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);

            if ($upstream === false) {
                fclose($client);

                continue;
            }

            $dropped = self::relay($client, $upstream, $counts['dropped'] < $drops ? $frame : null);

            if ($dropped) {
                $counts['dropped']++;
                self::writeReport($reportFile, $counts);
            }
        }
    }

    /**
     * Relays until either side closes or the fault fires.
     *
     * @param  resource  $client
     * @param  resource  $upstream
     * @return bool whether the fault fired on this connection
     */
    private static function relay($client, $upstream, ?string $frame): bool
    {
        $carry = '';

        try {
            while (true) {
                $read = [$client, $upstream];
                $write = $except = null;

                if (stream_select($read, $write, $except, 60) === false) {
                    return false;
                }

                foreach ($read as $socket) {
                    $chunk = stream_socket_recvfrom($socket, 65536);

                    if ($chunk === false || $chunk === '') {
                        return false;
                    }

                    if ($socket === $upstream) {
                        self::send($client, $chunk);

                        continue;
                    }

                    if ($frame !== null && str_contains($carry.$chunk, $frame)) {
                        if ($frame === self::CommitFrame) {
                            self::send($upstream, $chunk);
                            self::discardReply($upstream);
                        }

                        return true;
                    }

                    $carry = substr($carry.$chunk, -self::Carry);
                    self::send($upstream, $chunk);
                }
            }
        } finally {
            @fclose($client);
            @fclose($upstream);
        }
    }

    /**
     * Reads the server's reply to COMMIT until ReadyForQuery, or 2 s.
     *
     * @param  resource  $upstream
     */
    private static function discardReply($upstream): void
    {
        $reply = '';
        $deadline = microtime(true) + 2.0;

        while (! str_contains($reply, self::ReadyForQuery) && microtime(true) < $deadline) {
            $read = [$upstream];
            $write = $except = null;

            if (stream_select($read, $write, $except, 0, 100_000) !== 1) {
                continue;
            }

            $chunk = stream_socket_recvfrom($upstream, 65536);

            if ($chunk === false || $chunk === '') {
                return;
            }

            $reply .= $chunk;
        }
    }

    /**
     * @param  resource  $socket
     */
    private static function send($socket, string $bytes): void
    {
        while ($bytes !== '') {
            $written = @fwrite($socket, $bytes);

            if ($written === false || $written === 0) {
                return;
            }

            $bytes = substr($bytes, $written);
        }
    }

    /**
     * @param  array{connections: int, dropped: int}  $counts
     */
    private static function writeReport(string $file, array $counts): void
    {
        file_put_contents($file.'.tmp', json_encode($counts));
        rename($file.'.tmp', $file);
    }
}
