<?php
declare(strict_types=1);

// Exercise the same one-request processes the host stages. No Composer or extensions.
const DISCOVERY = 'lekalo-php-discovery';
const EXPRESSIONS = 'lekalo-expressions-php';
const ATTACHMENTS = 'lekalo-laravel-attachments';
const PROTOCOL = 'lekalo/runtime/v1';

function expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function executeService(array $argv, string $input): array
{
    $file = tmpfile();
    expect($file !== false && fwrite($file, $input) === strlen($input) && rewind($file), 'prepare stdin');
    $process = proc_open($argv, [$file, ['pipe', 'w'], ['pipe', 'w']], $pipes);
    expect(is_resource($process), 'start ' . $argv[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    fclose($file);
    return [proc_close($process), $out, $err];
}

function runService(string $service, string $input, bool $valid): ?object
{
    [$exit, $out, $err] = executeService([PHP_BINARY, '-n', __DIR__ . "/../services/$service.php"], $input);
    $reference = getenv('LEKALO_SERVICE_REFERENCE');
    if ($reference !== false && $reference !== '') {
        [$status, $bytes] = executeService(["$reference/$service"], $input);
        expect([$exit, $out] === [$status, $bytes], "$service disagrees with reference on " . substr($input, 0, 192));
    }
    if (!$valid) {
        expect($exit === 1 && $out === '' && $err !== '', "$service must refuse malformed input");
        return null;
    }
    expect($exit === 0 && $err === '', "$service failed $err");
    $response = json_decode($out, false, 128, JSON_THROW_ON_ERROR);
    expect($response->protocol === PROTOCOL && $response->request_id === requestId(), "$service envelope");
    return $response->result;
}

function requestId(): string
{
    return 'sha256:' . str_repeat('1', 64);
}

function request(string $service, string $operation, array $input = [], bool $valid = true): ?object
{
    return runService($service, json_encode(['protocol' => PROTOCOL, 'request_id' => requestId(),
        'operation' => $operation, 'input' => $input], JSON_THROW_ON_ERROR), $valid);
}

foreach ([DISCOVERY => 'discovery.inspect', EXPRESSIONS => 'expressions.render', ATTACHMENTS => 'attachments.check'] as $service => $op) {
    $metadata = request($service, 'describe');
    expect($metadata->id === $service && in_array($op, $metadata->operations, true), "$service metadata");
    request($service, 'unknown', [], false);
    request($service, $op, [], false);
    runService($service, '{', false);
    runService($service, str_repeat(' ', 8388609), false);
}

$manifest = request(DISCOVERY, 'discovery.describe');
expect($manifest->files === ['composer.json', 'composer.lock', 'artisan'] && $manifest->reads === ['composer.json'], 'discovery scope');
$composer = ['name' => 'example/app', 'require' => ['laravel/framework' => '*'],
    'require-dev' => ['symfony/framework-bundle' => '*'], 'scripts' => ['test' => 'ignored', 'ci' => [], 'other' => 'ignored']];
$files = [['path' => 'src/composer.lock'], ['path' => 'src/composer.json', 'value' => $composer,
    'content' => json_encode(array_reverse($composer, true), JSON_THROW_ON_ERROR)], ['path' => 'src/artisan']];
function inspectFiles(array $files, bool $valid = true): ?object
{
    return request(DISCOVERY, 'discovery.inspect', ['schema' => 'lekalo/discovery/v1', 'files' => $files], $valid);
}
$result = inspectFiles($files);
expect($result->modules[0]->path === 'src' && $result->names[0]->name === 'example/app'
    && $result->managers[0]->detail === 'composer' && $result->refused === [], 'nested module');
expect(array_column($result->hints, 'label') === ['laravel', 'symfony'], 'framework hints');
expect(array_column($result->gates, 'command') === ['composer ci', 'composer test', 'php artisan test'], 'ordered gates');
$files[1]['value']['scripts']['ci'] = (object) [];
$result = inspectFiles($files);
expect($result->refused === ['src/composer.json'] && !$result->gates && !$result->names, 'refuse inconsistent JSON');
inspectFiles(array_fill(0, 10001, ['path' => 'file']), false);

$projection = ['schema' => 'lekalo/expression-projection/v1', 'identity' => 'probe', 'records' => [
    ['id' => "a'b", 'params' => [], 'result' => ['Scalar' => 'Int'],
        'body' => ['If' => [['Not' => ['Bool' => false]], ['Int' => 42], ['Int' => -1], 'Int']]],
    ['id' => 'text', 'params' => [], 'result' => ['Scalar' => 'Str'], 'body' => ['Str' => "é'\\"]],
]];
$result = request(EXPRESSIONS, 'expressions.render', $projection);
expect($result->schema === 'lekalo/expression-program/v1' && str_starts_with($result->program, "<?php\n"), 'PHP program');
$vectors = [];
foreach (["a'b", 'text', 'unknown'] as $id) {
    $vectors[] = ['id' => $id, 'expression' => $id, 'bindings' => (object) []];
}
[$exit, $out, $err] = executeService([PHP_BINARY, '-n', '-r', substr($result->program, 6)],
    json_encode(['vectors' => $vectors], JSON_THROW_ON_ERROR));
expect($exit === 0 && $err === '', "generated program failed $err");
$rows = json_decode($out, false, 128, JSON_THROW_ON_ERROR)->results;
expect($rows[0]->value === 42 && $rows[1]->value === "é'\\" && $rows[2]->error === 'expression-unknown', 'computed values');
$projection['records'][0]['body'] = ['Int' => '42'];
request(EXPRESSIONS, 'expressions.render', $projection, false);

function fixture(string $name): object
{
    return json_decode(file_get_contents(__DIR__ . "/services/$name.json"), false, 128, JSON_THROW_ON_ERROR);
}

function checkAttachment(string $family, ?string $code = null, ?callable $change = null): void
{
    $doc = fixture($family);
    $evidence = fixture("$family-evidence");
    if ($change) {
        $change($doc, $evidence);
    }
    $result = request(ATTACHMENTS, 'attachments.check', ['schema' => 'lekalo/attachment-check/v1',
        'family' => $family, 'document' => json_encode($doc, JSON_THROW_ON_ERROR), 'evidence' => $evidence]);
    expect($result->schema === 'lekalo/attachment-findings/v1', 'attachment schema');
    $codes = array_column($result->findings, 'code');
    expect($code === null ? !$codes : in_array("$family.$code", $codes, true),
        "$family expected $code, got " . implode(', ', $codes));
    foreach ($result->findings as $finding) {
        expect($finding->detail !== '' && property_exists($finding, 'pointer') && property_exists($finding, 'semantic_id'),
            'incomplete finding');
    }
}

foreach (['routes', 'operations'] as $family) {
    checkAttachment($family);
    checkAttachment($family, 'input-identity', fn($doc) => $doc->identity = 'other');
    checkAttachment($family, 'input-shape', fn($doc) => $doc->extra = 1);
    checkAttachment($family, 'input-order', fn($doc) => $doc->$family = array_reverse($doc->$family));
    checkAttachment($family, 'ir-digest', fn($doc) => $doc->irDigest = requestId());
    checkAttachment($family, 'evidence-unavailable', function ($doc, $evidence) {
        unset($evidence->digests->ir);
    });
}
checkAttachment('routes', 'input-limit', fn($d) => $d->routes = array_fill(0, 2049, $d->routes[0]));
checkAttachment('routes', 'scheme-unresolved', fn($d) => $d->policy->middleware[0]->scheme = 'foreign');
checkAttachment('routes', 'invokes-mismatch', fn($d) => $d->routes[0]->operation = 'planner.focus_task');
checkAttachment('routes', 'operation-unresolved', fn($d) => $d->routes[0]->operation = 'planner.unknown');
checkAttachment('routes', 'transport-unbound', fn($d, $e) => $e->transport->endpoints = []);
checkAttachment('routes', 'entry-required', function ($d) {
    unset($d->routes[9]->entry);
});
checkAttachment('operations', 'kind-mismatch', fn($d) => $d->operations[0]->kind = 'command');
checkAttachment('operations', 'registry-binding', fn($d) => $d->operations[0]->errors = ['planner.foreign']);
checkAttachment('operations', 'entry-required', fn($d) => $d->operations[1]->mode = 'custom');
checkAttachment('operations', 'query-write', fn($d) => $d->operations[0]->recipe = $d->operations[1]->recipe);
checkAttachment('operations', 'transaction-required', fn($d) => $d->operations[1]->transaction->mode = 'forbidden');
checkAttachment('operations', 'policy-unresolved', fn($d) => $d->operations[0]->policy = $d->operations[1]->policy);
checkAttachment('operations', 'recipe-coverage', fn($d) => $d->operations[1]->recipe->kept = []);
checkAttachment('operations', 'type-mismatch', fn($d) => $d->operations[1]->recipe->assignments[0]->value->enumCase->value = 'bad');
checkAttachment('operations', 'type-mismatch', fn($d) => $d->operations[1]->recipe->emit[0]->payload->task_id = ['literal' => true]);
checkAttachment('operations', 'registry-binding', fn($d) => $d->operations[1]->recipe->preconditions[0]->error = 'planner.foreign');

echo "PHP runtime services passed\n";
