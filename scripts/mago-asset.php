<?php
/** Select the archive and both checksums consumed by the Linux Mago job. */
declare(strict_types=1);

$lock = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$version = $lock['tool']['version'];
if (PHP_OS_FAMILY !== 'Linux' || php_uname('m') !== 'x86_64' || $version !== '1.0.0') {
    throw new RuntimeException('Unexpected Mago platform or version');
}
$platform = 'x86_64-unknown-linux-gnu';
foreach ($lock['probe']['artifacts'] as $entry) {
    if ($entry['platform'] !== $platform) {
        continue;
    }
    if ($entry['binary'] !== 'mago' || $entry['archive'] !== "mago-$version-$platform.tar.gz"
        || !preg_match('/^[a-f0-9]{64}$/D', $entry['archiveSha256'])
        || !preg_match('/^[a-f0-9]{64}$/D', $entry['binarySha256'])) {
        throw new RuntimeException("Invalid Mago artifact for $platform");
    }
    echo implode(' ', [$version, $entry['archive'], $entry['archiveSha256'], $entry['binarySha256']]), "\n";
    exit(0);
}
throw new RuntimeException("No Mago artifact for $platform");
