<?php
declare(strict_types=1);

// An instance is known only after a direct, file-local assignment to new Class.
// The rules package owns the class names, verb mapping and fluent API.
function instance_method_map(mixed $methods): array
{
    if (!is_object($methods)) {
        throw new UnexpectedValueException('instance-methods');
    }
    $map = [];
    foreach ($methods as $name => $value) {
        $key = strtolower($name);
        if (!preg_match('/^[a-z_][a-z0-9_]*$/D', $key) || array_key_exists($key, $map)) {
            throw new UnexpectedValueException('instance-method');
        }
        $map[$key] = $value;
    }
    return $map;
}

function instance_profiles(object $binding): array
{
    if (!is_array($binding->files ?? null) || !$binding->files || !is_object($binding->classes ?? null)) {
        throw new UnexpectedValueException('instance-binding');
    }
    foreach ($binding->files as $file) {
        if (!is_string($file) || $file === '') {
            throw new UnexpectedValueException('instance-file');
        }
    }
    $profiles = [];
    foreach ($binding->classes as $class => $profile) {
        $key = strtolower(ltrim($class, '\\'));
        if (!preg_match('/^[a-z_]\w*(?:\\\\[a-z_]\w*)*$/D', $key) || isset($profiles[$key])) {
            throw new UnexpectedValueException('instance-class');
        }
        $methods = instance_method_map($profile->methods ?? null);
        $minimum = $profile->min_args ?? 1;
        if (!$methods || !is_int($minimum) || $minimum < 1) {
            throw new UnexpectedValueException('instance-arguments');
        }
        foreach ($methods as $verb) {
            // Fixed HTTP verb, positional argument index, or a fluent setter only.
            if ($verb !== null && $verb !== 'ignore' && !(is_int($verb) && $verb > 0)
                && !(is_string($verb) && preg_match('/^[A-Z]+$/D', $verb))) {
                throw new UnexpectedValueException('instance-verb');
            }
        }
        $profiles[$key] = [$methods, $minimum];
    }
    if (!$profiles) {
        throw new UnexpectedValueException('instance-classes');
    }
    $chain = instance_method_map($binding->chain ?? new stdClass());
    foreach ($chain as $action) {
        if (!in_array($action, ['methods', 'metadata'], true)) {
            throw new UnexpectedValueException('instance-chain');
        }
    }
    return [$profiles, $chain];
}

function instance_verbs(array $arg): array
{
    $methods = count($arg) === 1 ? [parse_literal_string($arg[0])] : parse_string_list_arg($arg);
    foreach ($methods as $method) {
        if (!preg_match('/^[A-Z]+$/D', $method)) {
            throw new UnexpectedValueException('instance-verb');
        }
    }
    return $methods;
}

function instance_arguments(array $tokens, int &$i): array
{
    $args = split_arg_lists(capture_balanced($tokens, $i, '(', ')'));
    foreach ($args as $arg) {
        if ($arg[0][0] === T_ELLIPSIS || ($arg[1][1] ?? null) === ':') {
            throw new UnexpectedValueException('instance-positional-arguments');
        }
    }
    return $args;
}

function instance_registration(
    array $tokens,
    int &$i,
    array $profile,
    array $chain,
    array &$routes
): void {
    [$methods, $minimum] = $profile;
    $name = strtolower($tokens[$i + 2][1] ?? '');
    if (!array_key_exists($name, $methods)) {
        throw new UnexpectedValueException('unknown-router-call');
    }
    $i += 3;
    $args = instance_arguments($tokens, $i);
    $verb = $methods[$name];
    if ($verb === 'ignore' && ($tokens[$i][1] ?? null) === ';') {
        ++$i;
        return;
    }
    if ($verb === 'ignore' || count($args) < $minimum || count($args[0]) !== 1) {
        throw new UnexpectedValueException('instance-route');
    }
    $path = parse_route_path_literal($args[0][0]);
    $verbs = is_string($verb) ? [$verb] : [];
    if (is_int($verb) && isset($args[$verb])) {
        $verbs = instance_verbs($args[$verb]);
    }
    while (($tokens[$i][0] ?? null) === T_OBJECT_OPERATOR) {
        $action = $chain[strtolower($tokens[$i + 1][1] ?? '')] ?? null;
        $i += 2;
        $params = instance_arguments($tokens, $i);
        if ($action === 'methods' && count($params) === 1) {
            $verbs = instance_verbs($params[0]);
        } elseif ($action !== 'metadata' || count($params) !== 1) {
            throw new UnexpectedValueException('instance-chain');
        }
    }
    if (($tokens[$i][1] ?? null) !== ';') {
        throw new UnexpectedValueException('instance-statement');
    }
    ++$i;
    // A registration without explicit constraints does not prove a specific verb.
    foreach ($verbs as $method) {
        $routes[] = ['method' => $method, 'path' => $path];
    }
}

function instance_routes(array $tokens, array $profiles, array $chain): array
{
    $routes = $aliases = $instances = [];
    $namespace = '';
    $i = 0;
    while (isset($tokens[$i])) {
        $id = $tokens[$i][0];
        if ($id === T_USE) {
            parse_use_statement($tokens, $i, $aliases);
            continue;
        }
        if ($id === T_NAMESPACE) {
            ++$i;
            $namespace = $tokens[$i++][1];
            if (($tokens[$i++][1] ?? null) !== ';') {
                throw new UnexpectedValueException('instance-namespace');
            }
            $aliases = $instances = [];
            continue;
        }
        $var = $tokens[$i][1];
        if ($id === T_VARIABLE && isset($instances[$var]) && ($tokens[$i + 1][0] ?? null) === T_OBJECT_OPERATOR) {
            instance_registration($tokens, $i, $instances[$var], $chain, $routes);
            continue;
        }
        if (in_array($id, [T_RETURN, T_EXIT, T_THROW], true)) {
            break;
        }
        if (skip_route_declaration($tokens, $i)) {
            continue;
        }
        $statement = skip_route_control($tokens, $i) ?? skip_statement_tokens($tokens, $i);
        if ($id === T_VARIABLE && ($statement[1][1] ?? null) === '=') {
            unset($instances[$var]);
            if (($statement[2][0] ?? null) === T_NEW && isset($statement[3]) && is_name_token($statement[3])) {
                $class = resolve_php_class($statement[3], $aliases, $namespace);
                $end = 4;
                if (($statement[$end][1] ?? null) === '(') {
                    skip_balanced($statement, $end, '(', ')');
                }
                if (isset($profiles[$class]) && ($statement[$end][1] ?? null) === ';') {
                    $instances[$var] = $profiles[$class];
                    continue;
                }
            }
        }
        // Never reuse a receiver after an ambiguous write, alias or conditional call.
        foreach ($statement as [$type, $text]) {
            if ($type === T_VARIABLE && isset($instances[$text])) {
                throw new UnexpectedValueException('instance-scope');
            }
        }
    }
    return $routes;
}
