<?php
declare(strict_types=1);

require __DIR__ . '/lib/version-matrix.php';

$suites = array_slice($argv, 1) ?: ['tests/protocol.php', 'tests/analyzer.php', 'tests/composition.php', 'tests/services.php'];
exit(Lekalo\Tests\Matrix\run($suites, ['/work' => dirname(__DIR__)], '/work'));
