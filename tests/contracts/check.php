<?php
/** Compile the complete PHP contract set independently of the runtime. */
declare(strict_types=1);

use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Schemas\ExceptionSchema;

require (getenv('COMPOSER_VENDOR_DIR') ?: __DIR__ . '/vendor') . '/autoload.php';

const KEYWORDS = [
    '$schema', '$id', '$defs', '$ref', 'type', 'title', 'description', 'default', 'enum', 'const',
    'oneOf', 'allOf', 'anyOf', 'not', 'if', 'then', 'else',
];
const CONSTRAINTS = [
    'object' => ['properties', 'patternProperties', 'required', 'additionalProperties', 'maxProperties'],
    'array' => ['items', 'minItems', 'maxItems'],
    'string' => ['pattern', 'minLength', 'maxLength'],
    'number' => ['minimum', 'maximum'],
];

function check(bool $valid, string $reason): void
{
    if (!$valid) {
        throw new RuntimeException($reason);
    }
}

/** Force lazy schemas to compile, even on branches no positive fixture reaches. */
function compileNode(SchemaLoader $loader, object $root, object|bool $node,
                     ?string $parentType = null, array $declared = []): void
{
    if (is_bool($node)) {
        return;
    }
    // Opis defers parser errors until validation. Detect them without requiring sample input.
    $schema = $loader->loadObjectSchema($node);
    check(!($schema instanceof ExceptionSchema), 'Invalid schema at ' . json_encode($schema->info()->path()));
    foreach (['title', 'description'] as $keyword) {
        check(!property_exists($node, $keyword) || is_string($node->$keyword), "Invalid $keyword");
    }
    $type = $node->type ?? $parentType;
    check(!$parentType || $type === $parentType || ($type === 'integer' && $parentType === 'number'),
          'Inconsistent type in a conditional or combinator');
    $allowed = CONSTRAINTS[$type === 'integer' ? 'number' : $type] ?? [];
    $unknown = array_diff(array_keys((array) $node), KEYWORDS, $allowed);
    check(!$unknown, 'Unknown or inapplicable keywords ' . implode(', ', $unknown));
    if (isset($node->{'$ref'})) {
        $ref = $node->{'$ref'};
        check(str_starts_with($ref, '#/$defs/') && property_exists($root->{'$defs'}, substr($ref, 8)),
              "Unresolved local reference $ref");
    }
    check(isset($node->if) === (isset($node->then) || isset($node->else)), 'Incomplete conditional');
    $properties = (array) ($node->properties ?? []);
    $declared = array_merge($declared, array_keys($properties));
    $required = $node->required ?? [];
    check(!array_diff($required, $declared), 'Undeclared required property');
    check(count($required) === count(array_unique($required)), 'Duplicate required property');
    foreach (['$defs', 'properties', 'patternProperties'] as $map) {
        foreach ($node->$map ?? [] as $name => $child) {
            if ($map === 'patternProperties') {
                foreach (array_keys($properties) as $key) {
                    check(preg_match('~' . str_replace('~', '\\~', $name) . '~u', $key) === 0,
                          "Overlapping property pattern $name");
                }
            }
            compileNode($loader, $root, $child);
        }
    }
    foreach (['items', 'additionalProperties'] as $key) {
        if (isset($node->$key)) {
            compileNode($loader, $root, $node->$key);
        }
    }
    foreach (['if', 'then', 'else', 'not'] as $key) {
        if (isset($node->$key)) {
            compileNode($loader, $root, $node->$key, $type, $declared);
        }
    }
    foreach (['allOf', 'anyOf', 'oneOf'] as $key) {
        foreach ($node->$key ?? [] as $branch) {
            compileNode($loader, $root, $branch, $type, $declared);
        }
    }
}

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
        $root = json_decode(file_get_contents("$directory/$name"), false, 512, JSON_THROW_ON_ERROR);
        $id = explode('.schema.', $name)[0];
        check($root->{'$id'} === "https://dev.lekalo/$name", "Wrong id in $name");
        check($root->{'$schema'} === 'https://json-schema.org/draft/2020-12/schema', "Wrong draft in $name");
        check($root->properties->schemaVersion->const === "lekalo/$id/v0.4.0", "Wrong version in $name");
        compileNode($loader, $root, $root);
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
