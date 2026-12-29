<?php
/** Shared by the PHP kernel and its framework suites. Requires PHP 8.0+. */
declare(strict_types=1);

namespace Lekalo\Tests\Matrix;

/** Keep stderr ordered with stdout. Array commands pass suite paths literally. */
function execute(array $command): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) {
        return [1, 'Cannot start ' . $command[0]];
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), rtrim($output, "\n")];
}

function docker(): array
{
    $override = getenv('LEKALO_DOCKER');
    if ($override !== false && $override !== '') {
        return $override === 'sudo docker' ? ['sudo', 'docker'] : [$override];
    }
    return execute(['docker', 'info'])[0] === 0 ? ['docker'] : ['sudo', 'docker'];
}

/** @param array<string,string> $mounts Container path => local directory. */
function run(array $suites, array $mounts, string $workdir): int
{
    $docker = docker();
    $stable = execute([...$docker, 'image', 'inspect', 'php:8.6-cli'])[0] === 0;
    $versions = ['8.0', '8.1', '8.2', '8.3', '8.4', '8.5', $stable ? '8.6' : '8.6-rc'];
    $command = [...$docker, 'run', '--rm'];
    foreach ($mounts as $target => $source) {
        array_push($command, '-v', "$source:$target:ro");
    }
    $failed = false;
    foreach ($versions as $version) {
        foreach ($suites as $suite) {
            [$exit, $output] = execute([...$command, '-w', $workdir, "php:$version-cli", 'php', '-n', $suite]);
            $lines = explode("\n", $output);
            echo "php $version $suite: ";
            if ($exit === 0) {
                echo end($lines), "\n";
            } else {
                $failed = true;
                echo "FAILED\n", implode("\n", array_slice($lines, -5)), "\n";
            }
        }
    }
    return $failed ? 1 : 0;
}
