<?php
declare(strict_types=1);

// The runtime stages just this file. No project filesystem access or autoloader.
namespace Lekalo\Services\Attachments;

use InvalidArgumentException;
use JsonException;

function requireValue(bool $ok): void
{
    if (!$ok) {
        throw new InvalidArgumentException('invalid attachment request');
    }
}

function closed(mixed $value, array $keys): bool
{
    return is_object($value) && !array_diff(array_keys((array) $value), $keys);
}

function matches(mixed $value, string $pattern): bool
{
    return is_string($value) && preg_match($pattern, $value) === 1;
}

function symbol(mixed $value): bool
{
    return matches($value, '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D');
}

function field(mixed $value): bool
{
    return matches($value, '/^[a-z][a-zA-Z0-9_]*$/D');
}

function fqn(mixed $value): bool
{
    return matches($value, '/^[A-Z_][A-Za-z0-9_]{0,127}(?:\\\\[A-Z_][A-Za-z0-9_]{0,127}){1,7}$/D');
}

function canonical(array $values): bool
{
    for ($i = 1; $i < count($values); $i++) {
        if (strcmp($values[$i - 1], $values[$i]) >= 0) {
            return false;
        }
    }
    return true;
}

function strings(mixed $items): void
{
    requireValue(is_array($items));
    foreach ($items as $item) {
        requireValue(is_string($item));
    }
}

function typeName(mixed $type): string
{
    requireValue(is_object($type) && count((array) $type) === 1);
    if (is_string($type->ref ?? null)) {
        return $type->ref;
    }
    if (isset($type->list)) {
        return 'list<' . typeName($type->list) . '>';
    }
    requireValue(isset($type->optional));
    return typeName($type->optional) . '?';
}

function fieldTypes(mixed $fields): array
{
    requireValue(is_array($fields));
    $types = [];
    foreach ($fields as $field) {
        requireValue(is_string($field->name ?? null));
        $types[$field->name] = typeName($field->type ?? null);
    }
    ksort($types, SORT_STRING);
    return $types;
}

/** Missing optional collections default to empty. Explicit null is invalid. */
function collection(object $owner, string $key): array
{
    if (!property_exists($owner, $key)) {
        return [];
    }
    requireValue(is_array($owner->$key));
    return $owner->$key;
}

// Evidence belongs to the host protocol. Malformed evidence fails the request
// before a user document can produce findings, even for an unused definition.
function definitions(mixed $e): array
{
    requireValue(is_string($e->project ?? null) && is_object($e->digests ?? null));
    strings(array_values((array) $e->digests));
    strings($e->transport_errors ?? null);
    if (isset($e->registry)) {
        requireValue(is_object($e->registry));
        foreach ($e->registry as $binding) {
            requireValue(is_string($binding->kind ?? null));
            strings($binding->errors ?? null);
        }
    }
    if (isset($e->transport)) {
        $transport = $e->transport;
        requireValue(is_string($transport->projectId ?? null) && is_string($transport->irRef->digest ?? null));
        requireValue(is_array($transport->endpoints ?? null));
        foreach ($transport->endpoints as $endpoint) {
            requireValue(is_string($endpoint->endpoint ?? null));
        }
        foreach (collection($transport, 'securitySchemes') as $scheme) {
            requireValue(is_string($scheme->id ?? null));
        }
    }
    requireValue(is_array($e->ir->definitions ?? null));
    $index = [];
    foreach ($e->ir->definitions as $def) {
        requireValue(is_string($def->id ?? null) && is_string($def->kind ?? null));
        switch ($def->kind) {
            case 'command':
                fieldTypes(collection($def, 'input'));
                strings(collection($def, 'effects'));
                break;
            case 'entity':
                fieldTypes($def->fields ?? null);
                strings($def->identity ?? null);
                break;
            case 'event':
                fieldTypes(collection($def, 'payload'));
                break;
            case 'enum':
                requireValue(is_array($def->values ?? null));
                foreach ($def->values as $case) {
                    requireValue(is_string($case->value ?? null));
                }
                break;
            case 'policy':
                strings(collection($def, 'applies_to'));
                break;
            case 'effect':
                strings(collection($def, 'emits'));
                break;
            case 'endpoint':
                requireValue(is_string($def->invokes ?? null));
                break;
            default:
                requireValue(in_array($def->kind, ['query', 'scalar', 'value-object', 'relation', 'scenario', 'target-binding'], true));
        }
        $index[$def->id] = $def;
    }
    return $index;
}

final class Validator
{
    private array $findings = [];
    private array $definitions;
    private const DIGESTS = [
        'ir' => ['irDigest', 'ir-digest', 'IR evidence bytes than the staged home'],
        'transport' => ['transportDigest', 'transport-digest', 'transport attachment bytes than the canonical home'],
        'types' => ['typesInputDigest', 'types-unbound', 'types-input bytes than the committed document'],
        'operations' => ['operationsInputDigest', 'operations-unbound', 'operations-input bytes than the committed document'],
    ];

    public function __construct(private string $family, private object $evidence)
    {
        $this->definitions = definitions($evidence);
    }

    private function add(string $code, ?string $id, ?string $pointer, string $detail): void
    {
        $this->findings[] = [
            'code' => $this->family . '.' . $code, 'detail' => $detail,
            'pointer' => $pointer, 'semantic_id' => $id,
        ];
    }

    private function shape(?string $pointer, string $detail, ?string $id = null): void
    {
        $this->add('input-shape', $id, $pointer, $detail);
    }

    public function check(string $text): array
    {
        $family = $this->family;
        $routes = $family === 'routes';
        $digests = $routes ? self::DIGESTS : array_intersect_key(self::DIGESTS, ['ir' => true, 'types' => true]);
        try {
            $doc = json_decode($text, false, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            $this->shape(null, "the $family input is not valid JSON");
            return $this->findings;
        }
        $allowed = array_merge(['schemaVersion', 'identity', 'projectId', 'policy', $family], array_column($digests, 0));
        if (!is_object($doc)) {
            $this->shape(null, "the $family input is not a JSON object");
        } elseif (!closed($doc, $allowed)) {
            $this->shape(null, "the $family input carries an unknown member");
        } elseif (($doc->schemaVersion ?? null) !== "lekalo/php-$family-input/v0.4.0"
            || ($doc->identity ?? null) !== "dev.lekalo.php-$family-input@0.4.0") {
            $this->add('input-identity', null, null, "the $family input does not carry the closed v0.4.0 identity");
        } else {
            if (!matches($doc->projectId ?? null, '/^[a-z][a-z0-9_]*$/D')) {
                $this->shape('/projectId', 'projectId must be a lowercase snake token');
            }
            foreach ($digests as [$key]) {
                if (!matches($doc->$key ?? null, '/^sha256:[a-f0-9]{64}$/D')) {
                    $this->shape("/$key", 'digests are canonical `sha256:<64 lowercase hex>` spellings');
                }
            }
            if (isset($doc->policy)) {
                $this->policy($doc->policy);
            }
            $this->records($doc->$family ?? null);
            if (!$this->findings) {
                $this->join($doc, $digests);
            }
        }
        return $this->findings;
    }

    private function policy(mixed $policy): void
    {
        $routes = $this->family === 'routes';
        if (!is_object($policy)) {
            $this->shape('/policy', "the $this->family policy carries no known member");
            return;
        }
        if ($routes && !closed($policy, ['namespacePrefix', 'middleware'])) {
            $this->shape('/policy', 'the routes policy carries an unknown member');
        }
        if (!property_exists($policy, 'namespacePrefix')) {
            $this->shape('/policy', $routes ? 'the routes policy requires namespacePrefix' : 'the operations policy carries no known member');
        } elseif (!fqn($policy->namespacePrefix)) {
            $this->shape('/policy/namespacePrefix', 'the namespace prefix must be a bounded PHP FQN spelling');
        }
        if (!$routes || !isset($policy->middleware)) {
            return;
        }
        if (!is_array($policy->middleware)) {
            $this->shape('/policy/middleware', 'middleware mappings are an array');
            return;
        }
        if (count($policy->middleware) > 16) {
            $this->shape('/policy/middleware', 'at most 16 middleware mappings are bounded');
        }
        $schemes = [];
        foreach ($policy->middleware as $i => $binding) {
            if (!closed($binding, ['scheme', 'middleware'])
                || !matches($binding->scheme ?? null, '/^[a-z][a-z0-9_]{0,63}$/D')
                || !matches($binding->middleware ?? null, '/^[A-Za-z][A-Za-z0-9:_.-]{0,127}$/D')) {
                $this->shape("/policy/middleware/$i", 'a middleware mapping names one declared scheme and one bounded middleware spelling');
            } else {
                $schemes[] = $binding->scheme;
            }
        }
        if (count(array_unique($schemes)) !== count($schemes)) {
            $this->add('input-order', null, '/policy/middleware', 'middleware mappings are canonical: one entry per scheme');
        }
    }

    private function records(mixed $items): void
    {
        $family = $this->family;
        $routes = $family === 'routes';
        if (!is_array($items) || !$items) {
            $this->shape("/$family", "$family is a required non-empty array");
            return;
        }
        if ($routes && count($items) > 2048) {
            $this->add('input-limit', null, '/routes', 'at most 2048 route records are bounded');
        }
        $ids = [];
        foreach ($items as $i => $item) {
            $before = count($this->findings);
            if ($routes) {
                $this->route($item, "/routes/$i");
            } else {
                $this->operation($item, "/operations/$i");
            }
            if (count($this->findings) === $before) {
                $ids[] = $item->id;
            }
        }
        if (!canonical($ids)) {
            $noun = $routes ? 'route' : 'operation';
            $this->add('input-order', null, "/$family", "$noun records are canonical: sorted by id, duplicates refuse");
        }
    }

    private function route(mixed $item, string $path): void
    {
        $dotted = '/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D';
        if (!is_object($item)) {
            $this->shape($path, 'a route record is a JSON object');
        } elseif (!closed($item, ['id', 'operation', 'mode', 'entry'])) {
            $this->shape($path, 'the route record carries an unknown member');
        } elseif (!matches($item->id ?? null, $dotted)) {
            $this->shape('/id', 'the route id is the dotted endpoint symbol');
        } elseif (!matches($item->operation ?? null, $dotted)) {
            $this->shape('/operation', 'the operation is the dotted command/query symbol', $item->id);
        } elseif (!in_array($item->mode ?? null, ['managed', 'checked'], true)) {
            $this->shape('/mode', 'the mode is `managed` or `checked`', $item->id);
        } elseif (isset($item->entry) && (!closed($item->entry, ['fqn', 'method'])
            || !fqn($item->entry->fqn ?? null) || !matches($item->entry->method ?? null, '/^[a-z][a-zA-Z0-9_]{0,63}$/D'))) {
            $this->shape('/entry', 'the entry is one bounded PHP FQN and one public method spelling', $item->id);
        }
    }

    private function operation(mixed $item, string $path): void
    {
        if (!is_object($item)) {
            $this->shape($path, 'an operation record is a JSON object');
            return;
        }
        if (!closed($item, ['id', 'kind', 'mode', 'entry', 'recipe', 'errors', 'policy', 'transaction'])) {
            $this->shape($path, 'an operation record carries an unknown member');
            return;
        }
        $id = symbol($item->id ?? null) ? $item->id : null;
        if ($id === null) {
            $this->shape('/id', 'the operation id must be a `module.name` semantic id');
        }
        if (!is_string($item->kind ?? null)) {
            $this->shape('/kind', 'the operation kind is required', $id);
        } elseif (!in_array($item->kind, ['command', 'query'], true)) {
            $this->shape('/kind', 'the operation kind is command or query', $id);
        }
        if (!is_string($item->mode ?? null)) {
            $this->shape('/mode', 'the implementation mode is required', $id);
        } elseif (!in_array($item->mode, ['managed', 'scaffold-once', 'checked', 'custom'], true)) {
            $this->shape('/mode', 'the mode is one of managed, scaffold-once, checked, custom', $id);
        }
        if (isset($item->entry)) {
            $entry = $item->entry;
            if (!fqn($entry->fqn ?? null)) {
                $this->shape('/entry/fqn', 'the entrypoint FQN must be a bounded PHP FQN', $id);
            }
            if (($entry->method ?? null) !== 'handle') {
                $this->shape('/entry/method', 'v0.4.0 closes the public business entrypoint to `handle`', $id);
            }
            if (!matches($entry->path ?? null, '~^(?!/)(?!.*\.\.)[a-z0-9_./-]*\.php$~D')) {
                $this->shape('/entry/path', 'the entrypoint path must be a lowercase logical .php path', $id);
            }
        }
        if (isset($item->recipe)) {
            $this->recipe($item->recipe, $id);
        }
        $errors = [];
        if (is_array($item->errors ?? [])) {
            foreach ($item->errors ?? [] as $i => $error) {
                if (symbol($error)) {
                    $errors[] = $error;
                } else {
                    $this->shape("/errors/$i", 'each declared error is a semantic id', $id);
                }
            }
            if (!canonical($errors)) {
                $this->add('input-order', $id, '/errors', 'declared errors are canonical: sorted, unique');
            }
        } else {
            $this->shape('/errors', 'errors is an array of semantic ids', $id);
        }
        if (isset($item->policy) && !symbol($item->policy->id ?? null)) {
            $this->shape('/policy/id', 'the policy binding names one policy semantic id', $id);
        }
        if (isset($item->transaction) && !in_array($item->transaction->mode ?? null, ['required', 'forbidden'], true)) {
            $this->add('transaction-unsupported', $id, '/transaction/mode', 'v0.4.0 closes the transaction mode to required or forbidden');
        }
    }

    private function recipe(mixed $r, ?string $id): void
    {
        if (!is_object($r)) {
            $this->shape('/recipe', 'a recipe is a JSON object', $id);
            return;
        }
        $allowed = match ($r->kind ?? null) {
            'port-delegation' => ['kind', 'port', 'method', 'result'],
            'single-entity-update' => ['kind', 'entity', 'key', 'assignments', 'kept', 'preconditions', 'missingBehavior', 'emit'],
            default => null,
        };
        if ($allowed === null) {
            $this->add('recipe-unsupported', $id, '/recipe/kind', 'the recipe kind is not part of the closed v0.4.0 vocabulary');
            return;
        }
        if (!closed($r, $allowed)) {
            $this->shape('/recipe', 'the recipe carries an unknown member', $id);
            return;
        }
        if ($r->kind === 'port-delegation') {
            if (!matches($r->port ?? null, '/^[A-Z][A-Za-z0-9_]*$/D')) {
                $this->shape('/recipe/port', 'the delegation port is a PascalCase interface stem', $id);
            }
            if (!field($r->method ?? null)) {
                $this->shape('/recipe/method', 'the delegation method is a camelCase identifier', $id);
            }
            return;
        }
        if (!symbol($r->entity ?? null)) {
            $this->shape('/recipe/entity', 'the updated entity must be a semantic id', $id);
        }
        if (!field($r->key ?? null)) {
            $this->shape('/recipe/key', 'the key must be a command input field name', $id);
        }
        if (!is_array($r->assignments ?? null)) {
            $this->shape('/recipe/assignments', 'assignments is a required array of {field, value} pairs', $id);
        } else {
            foreach ($r->assignments as $i => $item) {
                if (!field($item->field ?? null) || self::operand($item->value ?? null) === null) {
                    $this->shape("/recipe/assignments/$i", 'an assignment pairs one entity field with one closed typed operand', $id);
                }
            }
        }
        if (!property_exists($r, 'kept')) {
            $this->shape('/recipe/kept', 'the kept member is required (possibly empty)', $id);
        }
        // Normalize optional v0.4.0 collections once for the join.
        $r->kept = is_array($r->kept ?? null) ? array_filter($r->kept, __NAMESPACE__ . '\field') : [];
        $r->preconditions = is_array($r->preconditions ?? null) ? $r->preconditions : [];
        foreach ($r->preconditions as $i => $condition) {
            if (!field($condition->field ?? null) || !symbol($condition->error ?? null)) {
                $this->shape("/recipe/preconditions/$i", 'a precondition names one entity field and one declared error', $id);
            }
            if (self::operand($condition->equals ?? null) === null) {
                $this->shape("/recipe/preconditions/$i/equals", 'a precondition operand is one closed typed operand', $id);
            }
        }
        if (!symbol($r->missingBehavior->error ?? null)) {
            $this->shape('/recipe/missingBehavior', 'the missing-record behavior names one declared error', $id);
        }
        $r->emit = is_array($r->emit ?? null) ? $r->emit : [];
        foreach ($r->emit as $i => $emission) {
            $path = "/recipe/emit/$i";
            if (!symbol($emission->event ?? null)) {
                $this->shape($path, 'an emission names one event semantic id', $id);
                continue;
            }
            if (!is_object($emission->payload ?? null)) {
                $this->shape("$path/payload", 'an emission payload is a field-to-operand object', $id);
                continue;
            }
            $payload = (array) $emission->payload;
            ksort($payload, SORT_STRING);
            foreach ($payload as $name => $operand) {
                if (!field($name)) {
                    $this->shape("$path/payload/$name", 'payload field names are camelCase identifiers', $id);
                } elseif (self::operand($operand) === null) {
                    $this->shape("$path/payload/$name", 'a payload operand is one closed typed operand', $id);
                }
            }
            $emission->payload = $payload;
        }
    }

    private static function operand(mixed $o): ?string
    {
        foreach (['fromInput', 'fromEntity'] as $name) {
            if (is_string($o->$name ?? null)) {
                return field($o->$name) ? $name : null;
            }
        }
        if (is_object($o) && property_exists($o, 'enumCase')) {
            return symbol($o->enumCase->type ?? null) && matches($o->enumCase->value ?? null, '/^[A-Za-z0-9_-]{1,64}$/D')
                ? 'enumCase' : null;
        }
        $v = $o->literal ?? null;
        return is_bool($v) || is_int($v) || (is_string($v) && strlen($v) <= 256) ? 'literal' : null;
    }

    private function join(object $doc, array $digests): void
    {
        $e = $this->evidence;
        $routes = $this->family === 'routes';
        if ($doc->projectId !== $e->project || array_diff_key($digests, (array) $e->digests)) {
            $this->add('evidence-unavailable', null, null, $routes
                ? 'the staged IR evidence, the transport home, or a bound types/operations input is missing'
                : 'the staged IR evidence or the bound types input is missing');
            return;
        }
        foreach ($digests as $name => [$key, $code, $detail]) {
            if ($e->digests->$name !== $doc->$key) {
                $this->add($code, null, "/$key", "the input names different $detail");
            }
        }
        if ($routes) {
            if (!isset($e->transport)) {
                $this->add('transport-unbound', null, null, 'the project declares no transport home; no route can join the wire');
                return;
            }
            if ($e->transport->projectId !== $doc->projectId) {
                $this->add('transport-project-mismatch', null, null, 'the transport attachment binds a different project id');
            }
        }
        if (!isset($e->registry)) {
            $this->add('registry-invalid', null, null, 'the bound error registry failed to validate');
            return;
        }
        if ($routes) {
            $this->joinRoutes($doc, $e->transport);
        } else {
            foreach ($doc->operations as $item) {
                $this->joinOperation($item);
                if (($item->recipe->kind ?? null) === 'single-entity-update') {
                    $this->checkEnums($item->id, $item->recipe);
                }
            }
        }
    }

    private function joinRoutes(object $doc, object $transport): void
    {
        $e = $this->evidence;
        if ($e->transport_errors) {
            $this->add('transport-invalid', null, null, 'the transport attachment does not validate against the compiled project: '
                . implode(',', $e->transport_errors));
            return;
        }
        if ($transport->irRef->digest !== $e->digests->ir) {
            $this->add('transport-ir-mismatch', null, null, 'the transport attachment binds different IR bytes than the staged evidence');
        }
        $schemes = array_column($transport->securitySchemes ?? [], 'id');
        foreach ($doc->policy->middleware ?? [] as $binding) {
            if (!in_array($binding->scheme, $schemes, true)) {
                $this->add('scheme-unresolved', null, '/policy/middleware',
                    "the middleware mapping names `$binding->scheme`, which the attachment never declares");
            }
        }
        $endpoints = array_fill_keys(array_column($transport->endpoints, 'endpoint'), true);
        foreach ($doc->routes as $item) {
            $id = $item->id;
            $endpoint = $this->definitions[$id] ?? null;
            if (($endpoint->kind ?? null) !== 'endpoint') {
                $this->add('endpoint-unresolved', $id, null, 'the route id is not a compiled IR endpoint definition');
                continue;
            }
            if ($endpoint->invokes !== $item->operation) {
                $this->add('invokes-mismatch', $id, '/operation',
                    "the endpoint invokes `$endpoint->invokes`, the record declares `$item->operation`");
            }
            if (!in_array($this->definitions[$item->operation]->kind ?? null, ['command', 'query'], true)) {
                $this->add('operation-unresolved', $id, '/operation', 'the invoked operation is not a compiled command or query definition');
            }
            if (($item->mode === 'checked') !== isset($item->entry)) {
                $this->add('entry-required', $id, '/entry', $item->mode === 'checked'
                    ? 'checked records declare their existing controller entrypoint'
                    : 'managed records never declare a foreign entrypoint');
            }
            if (!isset($endpoints[$id])) {
                $this->add('transport-unbound', $id, null, 'the transport attachment binds no wire surface for this endpoint');
            }
        }
    }

    private function joinOperation(object $item): void
    {
        $id = $item->id;
        $def = $this->definitions[$id] ?? null;
        if (!$def) {
            $this->add('operation-unresolved', $id, null, 'the operation id is not a compiled IR definition');
            return;
        }
        if ($def->kind !== $item->kind) {
            $this->add('kind-mismatch', $id, null, "the IR declares kind `$def->kind`, the record declares `$item->kind`");
        }
        $native = in_array($item->mode, ['checked', 'custom'], true);
        if ($native !== isset($item->entry)) {
            $this->add('entry-required', $id, '/entry', $native
                ? 'checked and custom records declare their native entrypoint'
                : 'managed and scaffold-once records never declare a foreign entrypoint');
        }
        if ($native === isset($item->recipe)) {
            $this->add('recipe-required', $id, '/recipe', $native
                ? 'recipes belong to managed and scaffold-once records only'
                : 'a managed or scaffold-once record names one closed recipe');
        }
        $binding = $this->evidence->registry->$id ?? null;
        if (!$binding) {
            $this->add('registry-binding', $id, '/errors', 'the embedded error registry binds no contract for this operation');
        } else {
            if ($binding->kind !== $item->kind) {
                $this->add('registry-binding', $id, '/errors', 'the registry binds a different operation kind');
            }
            $bound = $binding->errors;
            sort($bound, SORT_STRING);
            if ($bound !== ($item->errors ?? [])) {
                $this->add('registry-binding', $id, '/errors', 'the declared errors must equal the #62 registry binding set exactly');
            }
        }
        if (isset($item->policy)) {
            $policy = $this->definitions[$item->policy->id] ?? null;
            if (!$policy) {
                $this->add('policy-unresolved', $id, '/policy/id', 'the policy id is not a compiled IR definition');
            } elseif ($policy->kind !== 'policy') {
                $this->add('policy-unresolved', $id, '/policy/id', 'the policy id names a non-policy definition');
            } elseif (!in_array($id, $policy->applies_to ?? [], true)) {
                $this->add('policy-unresolved', $id, '/policy/id', 'the policy definition does not apply to this operation');
            }
        }
        $query = $item->kind === 'query';
        $transaction = ($item->transaction->mode ?? null) === 'required';
        if ($query && $transaction) {
            $this->add('transaction-unsupported', $id, '/transaction', 'a query never opens a transaction');
        }
        if (!isset($item->recipe)) {
            return;
        }
        $r = $item->recipe;
        if ($r->kind === 'port-delegation') {
            if (!symbol($r->result ?? null)) {
                return;
            }
            if ($query) {
                $this->add('query-write', $id, '/recipe/result', 'a query derives its result from the IR returns; a declared recipe result is redundant');
            }
            $result = $this->definitions[$r->result] ?? null;
            if (!$result) {
                $this->add('type-unresolved', $id, '/recipe/result', 'the declared result is not a compiled IR definition');
            } elseif (!in_array($result->kind, ['scalar', 'enum', 'value-object', 'entity'], true)) {
                $this->add('type-unresolved', $id, '/recipe/result', 'the declared result is not a mappable type definition');
            }
            return;
        }
        if (!$transaction) {
            $this->add('transaction-required', $id, '/transaction',
                'a write recipe requires the required transaction binding: the body runs inside the TransactionPort');
        }
        if ($query) {
            $this->add('query-write', $id, '/recipe', 'a query can never carry a write recipe; reads stay reads');
        } elseif ($def->kind === 'command') {
            $this->update($item, $def);
        }
    }

    private function update(object $item, object $command): void
    {
        $id = $item->id;
        $r = $item->recipe;
        $entity = $this->definitions[$r->entity] ?? null;
        if (($entity->kind ?? null) !== 'entity') {
            $this->add('entity-unresolved', $id, '/recipe/entity', 'the updated definition is not an entity');
            return;
        }
        if (count($entity->identity) !== 1) {
            $this->add('recipe-unsupported', $id, '/recipe/entity', 'v0.4.0 updates only single-identity entities');
            return;
        }
        $identity = $entity->identity[0];
        $inputs = fieldTypes($command->input ?? []);
        $fields = fieldTypes($entity->fields);
        if (!isset($inputs[$r->key]) || $inputs[$r->key] !== ($fields[$identity] ?? null)) {
            $this->add('type-mismatch', $id, '/recipe/key', 'the key input field type must equal the entity identity field type');
        }
        $covered = [];
        foreach (['assignments' => array_column($r->assignments, 'field'), 'kept' => $r->kept] as $group => $names) {
            $kind = $group === 'kept' ? 'kept' : 'assignment';
            foreach ($names as $name) {
                if (isset($covered[$name])) {
                    $this->add('recipe-coverage', $id, "/recipe/$group", "the field `$name` is covered twice ($covered[$name] and $kind)");
                }
                $covered[$name] = $kind;
            }
        }
        foreach ($fields as $name => $type) {
            if ($name !== $identity && !isset($covered[$name])) {
                $this->add('recipe-coverage', $id, '/recipe', "the entity field `$name` is neither assigned nor kept");
            }
        }
        foreach ($r->assignments as $assignment) {
            if (!isset($fields[$assignment->field])) {
                $this->add('recipe-coverage', $id, '/recipe/assignments', "the assigned field `$assignment->field` is not an entity field");
            } else {
                $this->checkOperand($id, $assignment->value, $fields[$assignment->field], $inputs, $fields);
            }
        }
        $errors = $item->errors ?? [];
        foreach ($r->preconditions as $test) {
            if (!isset($fields[$test->field])) {
                $this->add('recipe-coverage', $id, '/recipe/preconditions', "the precondition field `$test->field` is not an entity field");
            } else {
                $this->checkOperand($id, $test->equals, $fields[$test->field], $inputs, $fields);
            }
            if (!in_array($test->error, $errors, true)) {
                $this->add('registry-binding', $id, '/recipe/preconditions',
                    "the precondition error `$test->error` is not a declared error of this operation");
            }
        }
        if (!in_array($r->missingBehavior->error, $errors, true)) {
            $this->add('registry-binding', $id, '/recipe/missingBehavior', 'the missing-record error is not a declared error of this operation');
        }

        $events = [];
        foreach ($command->effects ?? [] as $effectId) {
            $effect = $this->definitions[$effectId] ?? null;
            if (($effect->kind ?? null) === 'effect') {
                foreach ($effect->emits ?? [] as $event) {
                    $events[$event] = true;
                }
            }
        }
        foreach ($r->emit as $emission) {
            $event = $emission->event;
            if (!isset($events[$event])) {
                $this->add('effect-unresolved', $id, '/recipe/emit', "the event `$event` is not emitted by any effect of this command");
            }
            $def = $this->definitions[$event] ?? null;
            if (($def->kind ?? null) !== 'event') {
                $this->add('type-unresolved', $id, '/recipe/emit', "the definition `$event` is not an event");
                continue;
            }
            $known = [];
            foreach ($def->payload ?? [] as $member) {
                $name = $member->name;
                $known[$name] = true;
                if (!isset($emission->payload[$name])) {
                    $this->add('recipe-coverage', $id, '/recipe/emit', "the event field `$name` has no operand");
                } else {
                    $this->checkOperand($id, $emission->payload[$name], typeName($member->type), $inputs, $fields);
                }
            }
            foreach (array_diff_key($emission->payload, $known) as $name => $_) {
                $this->add('recipe-coverage', $id, '/recipe/emit', "the payload operand `$name` is not an event field");
            }
        }
    }

    private function checkOperand(string $id, object $operand, string $target, array $inputs, array $fields): void
    {
        $kind = self::operand($operand);
        $value = $operand->$kind;
        if ($kind === 'literal') {
            $type = is_string($value) ? '#string' : (is_bool($value) ? '#boolean' : '#int');
            $detail = "a literal operand cannot carry the definition target `$target`";
        } elseif ($kind === 'enumCase') {
            $type = $value->type;
            $detail = "the enum case targets `$type`, the field carries `$target`";
        } else {
            $input = $kind === 'fromInput';
            $type = $input ? ($inputs[$value] ?? null) : ($fields[$value] ?? null);
            $source = $input ? 'input' : 'entity';
            $detail = $type === null
                ? "`$value` is not " . ($input ? 'a command input field' : 'an entity field')
                : "the $source field `$value` carries `$type`, the target needs `$target`";
        }
        if ($type !== $target) {
            $this->add('type-mismatch', $id, '/recipe', $detail);
        }
    }

    // Enum diagnostics follow all record diagnostics, including early exits.
    private function checkEnums(string $id, object $recipe): void
    {
        $operands = array_merge(array_column($recipe->assignments, 'value'), array_column($recipe->preconditions, 'equals'));
        foreach ($recipe->emit as $emission) {
            foreach ($emission->payload as $operand) {
                $operands[] = $operand;
            }
        }
        foreach ($operands as $operand) {
            if (self::operand($operand) !== 'enumCase') {
                continue;
            }
            $type = $operand->enumCase->type;
            $value = $operand->enumCase->value;
            $definition = $this->definitions[$type] ?? null;
            if (($definition->kind ?? null) !== 'enum') {
                $this->add('type-unresolved', $id, '/recipe', "the enum case type `$type` is not a compiled enum");
            } elseif (!in_array($value, array_column($definition->values, 'value'), true)) {
                $this->add('type-mismatch', $id, '/recipe', "the enum case value `$value` is not declared by `$type`");
            }
        }
    }
}

function dispatch(object $request): array
{
    if (($request->operation ?? null) === 'describe') {
        return ['capabilities' => [], 'id' => 'lekalo-laravel-attachments', 'operations' => ['attachments.check'],
            'rules_api' => [], 'version' => '0.1.0'];
    }
    $input = $request->input ?? null;
    requireValue(($request->operation ?? null) === 'attachments.check'
        && ($input->schema ?? null) === 'lekalo/attachment-check/v1'
        && in_array($input->family ?? null, ['operations', 'routes'], true)
        && is_string($input->document ?? null) && is_object($input->evidence ?? null));
    $validator = new Validator($input->family, $input->evidence);
    return ['findings' => $validator->check($input->document), 'schema' => 'lekalo/attachment-findings/v1'];
}

try {
    $raw = stream_get_contents(STDIN, 8388609);
    requireValue(is_string($raw) && strlen($raw) <= 8388608);
    $request = json_decode($raw, false, 128, JSON_THROW_ON_ERROR);
    requireValue(($request->protocol ?? null) === 'lekalo/runtime/v1');
    echo json_encode(['protocol' => $request->protocol, 'request_id' => $request->request_id ?? null,
        'result' => dispatch($request)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
} catch (InvalidArgumentException | JsonException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
