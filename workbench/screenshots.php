<?php

declare(strict_types=1);

/*
 * Regenerates the console screenshots in docs/images from the demo
 * workbench (testbench.yaml): builds it, serves it on 127.0.0.1 and takes
 * one 1440×900 headless Chrome screenshot per page, signed in through the
 * workbench's loopback-only demo login. Chrome and the server must share a
 * network: run this where both run (in a container, Chromium inside it).
 *
 *     php workbench/screenshots.php [--chrome=BIN] [--port=8765]
 *
 * Review every image by eye before committing it: only the fixtures'
 * generic names and the fake account ids may appear.
 */

$root = dirname(__DIR__);

/** page => console path */
$pages = [
    'fleet' => '/ops/fleet',
    'nodes' => '/ops/self/nodes',
    'alarms' => '/ops/self/alarms',
    'infra-mode' => '/ops/infra-mode',
];

$options = getopt('', ['chrome:', 'port:']);
$port = (int) ($options['port'] ?? 8765);

if ($port < 1024 || $port > 65535) {
    fwrite(STDERR, "--port must be between 1024 and 65535.\n");
    exit(2);
}

$chrome = is_string($options['chrome'] ?? null) ? $options['chrome'] : null;

foreach ($chrome === null ? ['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] : [] as $candidate) {
    $found = trim((string) shell_exec('command -v '.escapeshellarg($candidate).' 2>/dev/null'));

    if ($found !== '') {
        $chrome = $found;
        break;
    }
}

if ($chrome === null) {
    fwrite(STDERR, "No Chrome or Chromium found: pass --chrome=BIN.\n");
    exit(2);
}

/** Runs a command in the package root; returns its exit code. */
$run = static function (array $command) use ($root): int {
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $root);

    return is_resource($process) ? proc_close($process) : 1;
};

$testbench = [PHP_BINARY, $root.'/vendor/bin/testbench'];

// Testbench copies a .env and testbench.yaml into its skeleton while a
// command runs and removes them only when it exits by itself, which a
// stopped server does not: left there, the .env would leak into the test
// suite. Whatever this run adds is removed at the end.
$skeleton = $root.'/vendor/orchestra/testbench-core/laravel';
$leftovers = array_values(array_filter(
    [$skeleton.'/.env', $skeleton.'/bootstrap/cache/testbench.yaml', $skeleton.'/bootstrap/cache/testbench.yaml.backup'],
    static fn (string $file): bool => ! file_exists($file),
));
$cleanUp = static function () use ($leftovers): void {
    foreach ($leftovers as $file) {
        @unlink($file);
    }
};

if ($run([...$testbench, 'workbench:build']) !== 0) {
    $cleanUp();
    fwrite(STDERR, "workbench:build failed.\n");
    exit(1);
}

$log = tempnam(sys_get_temp_dir(), 'ops-serve-');
$profile = sys_get_temp_dir().'/ops-screenshots-'.bin2hex(random_bytes(6));
$server = proc_open([...$testbench, 'serve', '--host=127.0.0.1', '--port='.$port], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $root);
$failed = false;

try {
    if (! is_resource($server)) {
        throw new RuntimeException('Could not start testbench serve.');
    }

    $deadline = microtime(true) + 30;

    while (($socket = @fsockopen('127.0.0.1', $port, $errno, $error, 1)) === false) {
        if (microtime(true) > $deadline || ! proc_get_status($server)['running']) {
            throw new RuntimeException("The server did not open port {$port} within 30 s:\n".file_get_contents((string) $log));
        }

        usleep(250_000);
    }

    fclose($socket);

    foreach ($pages as $page => $path) {
        $file = "{$root}/docs/images/{$page}.png";
        @unlink($file);

        $command = [
            $chrome,
            '--headless=new',
            '--disable-gpu',
            '--hide-scrollbars',
            '--force-device-scale-factor=1',
            '--window-size=1440,900',
            '--virtual-time-budget=8000',
            '--user-data-dir='.$profile,
            '--screenshot='.$file,
            ...(function_exists('posix_geteuid') && posix_geteuid() === 0 ? ['--no-sandbox'] : []),
            "http://127.0.0.1:{$port}/workbench/login?to=".rawurlencode($path),
        ];

        if ($run($command) !== 0 || ! is_file($file) || filesize($file) === 0) {
            throw new RuntimeException("No screenshot for {$page}.");
        }

        fwrite(STDOUT, "docs/images/{$page}.png\n");
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    $failed = true;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }

    $cleanUp();

    @unlink((string) $log);

    if (is_dir($profile)) {
        exec('rm -rf '.escapeshellarg($profile));
    }
}

exit($failed ? 1 : 0);
