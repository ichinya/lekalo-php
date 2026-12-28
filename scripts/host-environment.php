<?php
/** Publish native paths before the staged host builds its test binaries. */
declare(strict_types=1);

$temp = realpath(sys_get_temp_dir());
$cwd = realpath('.');
if ($temp === false || $cwd === false || !getenv('GITHUB_ENV')) {
    throw new RuntimeException('Missing host environment');
}
$target = $cwd . DIRECTORY_SEPARATOR . 'target' . DIRECTORY_SEPARATOR . 'debug' . DIRECTORY_SEPARATOR;
$ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$values = [
    'TEMP' => $temp, 'TMP' => $temp, 'TMPDIR' => $temp,
    'LEKALO_BIN' => $target . 'lekalo' . $ext,
    'LEKALO_DEBUG_BIN' => $target . 'lekalo' . $ext,
    'LEKALO_SDK_ORACLE' => $target . 'adapter-sdk-oracle' . $ext,
];
$output = '';
foreach ($values as $key => $value) {
    if (strpbrk($value, "\r\n") !== false) {
        throw new RuntimeException("Invalid path for $key");
    }
    $output .= "$key=$value\n";
}
if (file_put_contents(getenv('GITHUB_ENV'), $output, FILE_APPEND) !== strlen($output)) {
    throw new RuntimeException('Cannot publish the host environment');
}
