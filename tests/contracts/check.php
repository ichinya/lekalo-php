<?php
/** Compile the complete PHP contract set independently of the runtime. */
declare(strict_types=1);

namespace Lekalo\Tests\Contracts;

use Opis\JsonSchema\SchemaLoader;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/schema.php';

/** Keep a regression test for deferred parser errors in unused properties. */
function checkInvalidSchemas(): void
{
    foreach ([
        ['type' => 'unknown'],
        ['type' => 'string', 'pattern' => '['],
        ['type' => 'string', 'minLength' => -1],
        ['type' => 'object', 'required' => ['missing']],
        ['type' => 'number', 'minLength' => 1],
        ['anyOf' => []],
        ['$ref' => '#/$defs/missing'],
        ['unknownKeyword' => true],
    ] as $invalid) {
        $root = (object) [
            'type' => 'object', '$defs' => (object) [],
            'properties' => (object) ['unused' => (object) $invalid],
        ];
        try {
            compileNode(new SchemaLoader(), $root, $root);
        } catch (RuntimeException) {
            continue;
        }
        throw new RuntimeException('Invalid schema accepted ' . json_encode($invalid));
    }
}

function checkContracts(): void
{
    $directory = dirname(__DIR__, 2) . '/contracts';
    $names = [];
    foreach (['operations', 'routes', 'types'] as $family) {
        foreach (['evidence', 'input', 'map'] as $kind) {
            $names[] = "php-$family-$kind.schema.v0.4.0.json";
        }
    }
    $found = preg_grep('/^php-(operations|routes|types)-.*\.v0\.4\.0\.json$/', scandir($directory));
    sort($found, SORT_STRING);
    check($found === $names, 'Unexpected PHP contract inventory');
    $loader = new SchemaLoader();
    foreach ($names as $name) {
        loadContract($loader, $directory, $name);
    }
    echo json_encode(['ok' => true, 'phpSchemas' => count($names)], JSON_THROW_ON_ERROR), "\n";
}

try {
    checkInvalidSchemas();
    checkContracts();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
