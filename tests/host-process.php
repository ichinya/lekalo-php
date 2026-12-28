<?php
/** Helpers for PHP package suites running in a provisioned Lekalo host. */
declare(strict_types=1);

namespace Lekalo\Tests\Host;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

function ensure(bool $condition, string $reason, string $detail = ''): void
{
    if (!$condition) {
        throw new RuntimeException($reason . "\n" . $detail);
    }
}

/** File-backed descriptors avoid pipe deadlocks, including on Windows. */
function run(
    array $argv,
    string $cwd,
    string $input = '',
    int $seconds = 120,
    ?array $env = null,
    int $maxOutputBytes = 1024 * 1024,
): array {
    $files = [tmpfile(), tmpfile(), tmpfile()];
    ensure(fwrite($files[0], $input) === strlen($input), 'write-stdin');
    rewind($files[0]);
    $process = @proc_open($argv, $files, $pipes, $cwd, $env);
    ensure(is_resource($process), 'spawn', $argv[0]);
    $deadline = hrtime(true) + $seconds * 1_000_000_000;
    try {
        while (($status = proc_get_status($process))['running']) {
            if (hrtime(true) > $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException("timeout\n" . $argv[0]);
            }
            usleep(10000);
        }
        foreach ([1, 2] as $i) {
            rewind($files[$i]);
            ensure(fstat($files[$i])['size'] <= $maxOutputBytes, 'output-limit', $argv[0]);
        }
        return [$status['exitcode'], stream_get_contents($files[1]), stream_get_contents($files[2])];
    } finally {
        proc_close($process);
        foreach ($files as $file) {
            fclose($file);
        }
    }
}

function findTool(string $key, string $fallback, ?string $version = null): ?string
{
    $override = getenv($key);
    foreach (explode(';', $override === false ? $fallback : $override) as $tool) {
        if ($tool === '') {
            continue;
        }
        try {
            [$exit, $stdout] = run([$tool, $version === null ? '-v' : '--version'], sys_get_temp_dir(), '', 30);
        } catch (RuntimeException) {
            continue;
        }
        if ($exit === 0 && ($version === null || trim($stdout) === "mago $version")) {
            return $tool;
        }
    }
    return null;
}

function sandbox(array $files, callable $work, ?string $base = null): mixed
{
    $root = ($base ?? sys_get_temp_dir()) . '/lekalo-php-' . bin2hex(random_bytes(12));
    ensure(mkdir($root, 0700), 'mkdir', $root);
    try {
        foreach ($files as $name => $bytes) {
            $path = "$root/$name";
            if (!is_dir(dirname($path))) {
                ensure(mkdir(dirname($path), 0700, true), 'mkdir', $name);
            }
            ensure(file_put_contents($path, $bytes) === strlen($bytes), 'write', $name);
        }
        return $work($root);
    } finally {
        $contents = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($contents, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isLink() || !$entry->isDir()) {
                unlink($entry->getPathname());
            } else {
                rmdir($entry->getPathname());
            }
        }
        rmdir($root);
    }
}
