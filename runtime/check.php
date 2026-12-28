<?php
declare(strict_types=1);

// Bounded static PHP syntax, declaration, and route reader. Never executes project PHP.

function ensure_tokenizer(): void
{
    if (!function_exists('token_get_all') && function_exists('dl') && PHP_SHLIB_SUFFIX === 'so') {
        @dl('tokenizer.so');
    }
    if (!function_exists('token_get_all')) {
        throw new UnexpectedValueException('tokenizer-unavailable');
    }
}

function supports_target_version(mixed $version): bool
{
    if (!is_string($version)) {
        return false;
    }
    if ($version === PHP_VERSION) {
        return true;
    }
    if (!preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:\.(0|[1-9][0-9]*))?$/D', $version, $match)) {
        return false;
    }
    if ((int) $match[1] !== PHP_MAJOR_VERSION) {
        return false;
    }
    $current = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
    return version_compare($current, $version, '>=');
}

/**
 * Lex PHP source with syntax validation (TOKEN_PARSE) and optional target-version
 * compatibility checks. Returns list of [token_id, text] pairs.
 *
 * @return list<array{0: int, 1: string}>
 */
function php_lex(string $source, ?string $targetVersion = null): array
{
    ensure_tokenizer();
    $rejectPhp81 = $targetVersion !== null && version_compare($targetVersion, '8.1', '<');
    $tokens = [];
    foreach (token_get_all($source, TOKEN_PARSE) as $token) {
        if (is_array($token)) {
            $id = $token[0];
            $text = $token[1];
            if ($rejectPhp81 && ((defined('T_ENUM') && $id === T_ENUM) || (defined('T_READONLY') && $id === T_READONLY))) {
                throw new UnexpectedValueException('target-version-syntax');
            }
            if (in_array($id, [T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $tokens[] = [$id, $text];
        } else {
            $tokens[] = [0, $token];
        }
    }
    return $tokens;
}

function token_opens(array $token, string $open): bool
{
    if ($token[1] === $open) {
        return true;
    }
    if ($open === '{' && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
        return true;
    }
    if ($open === '[' && $token[0] === T_ATTRIBUTE) {
        return true;
    }
    return false;
}

function skip_balanced(array $tokens, int &$i, string $open, string $close): void
{
    if (!isset($tokens[$i]) || !token_opens($tokens[$i], $open)) {
        throw new UnexpectedValueException('unbalanced');
    }
    ++$i;
    $depth = 1;
    while ($depth > 0 && isset($tokens[$i])) {
        if (token_opens($tokens[$i], $open)) {
            ++$depth;
        } elseif ($tokens[$i][1] === $close) {
            --$depth;
        }
        ++$i;
    }
    if ($depth !== 0) {
        throw new UnexpectedValueException('unbalanced');
    }
}

/**
 * Capture the tokens inside a balanced pair (excluding the outer delimiters).
 *
 * @return list<array{0: int, 1: string}>
 */
function capture_balanced(array $tokens, int &$i, string $open, string $close): array
{
    if (!isset($tokens[$i]) || !token_opens($tokens[$i], $open)) {
        throw new UnexpectedValueException('unbalanced');
    }
    $start = ++$i;
    $depth = 1;
    while ($depth > 0 && isset($tokens[$i])) {
        if (token_opens($tokens[$i], $open)) {
            ++$depth;
        } elseif ($tokens[$i][1] === $close) {
            --$depth;
        }
        ++$i;
    }
    if ($depth !== 0) {
        throw new UnexpectedValueException('unbalanced');
    }
    return array_slice($tokens, $start, $i - $start - 1);
}

/**
 * Split a flat argument token slice into top-level comma-separated argument lists.
 *
 * @return list<list<array{0: int, 1: string}>>
 */
function split_arg_lists(array $tokens): array
{
    if ($tokens === []) {
        return [];
    }
    $args = [];
    $current = [];
    $paren = 0;
    $bracket = 0;
    $brace = 0;
    foreach ($tokens as $token) {
        $text = $token[1];
        if ($paren === 0 && $bracket === 0 && $brace === 0 && $text === ',') {
            $args[] = $current;
            $current = [];
            continue;
        }
        if ($text === '(') {
            ++$paren;
        } elseif ($text === ')') {
            --$paren;
        } elseif (token_opens($token, '[')) {
            ++$bracket;
        } elseif ($text === ']') {
            --$bracket;
        } elseif (token_opens($token, '{')) {
            ++$brace;
        } elseif ($text === '}') {
            --$brace;
        }
        $current[] = $token;
    }
    if ($current !== []) {
        $args[] = $current;
    }
    return $args;
}

function parse_literal_string(array $token): string
{
    if ($token[0] !== T_CONSTANT_ENCAPSED_STRING) {
        throw new UnexpectedValueException('literal-string');
    }
    $raw = $token[1];
    $quote = $raw[0];
    $inner = substr($raw, 1, -1);
    if ($quote === "'") {
        return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
    }
    if (preg_match('/\\\\(?![\\\\"])/', $inner)) {
        throw new UnexpectedValueException('escaped-literal');
    }
    return str_replace(['\\"', '\\\\'], ['"', '\\'], $inner);
}

function parse_route_path_literal(array $token): string
{
    $value = parse_literal_string($token);
    if (preg_match('/[\s\x00-\x1f\x7f]/', $value)) {
        throw new UnexpectedValueException('path');
    }
    return $value;
}

function join_route_path(string $prefix, string $path): string
{
    $parts = [];
    foreach ([$prefix, $path] as $segment) {
        $trimmed = trim($segment, '/');
        if ($trimmed !== '') {
            $parts[] = $trimmed;
        }
    }
    $joined = $parts === [] ? '/' : '/' . implode('/', $parts);
    return (string) preg_replace('~/+~', '/', $joined);
}

function is_name_token(array $token): bool
{
    return in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true);
}

function resolve_php_class(array $token, array $aliases, string $namespace): string
{
    $id = $token[0];
    $raw = $token[1];
    if ($id === T_NAME_FULLY_QUALIFIED || str_starts_with($raw, '\\')) {
        return strtolower(ltrim($raw, '\\'));
    }
    if ($id === T_NAME_RELATIVE) {
        $rest = substr($raw, strlen('namespace\\'));
        return strtolower(ltrim($namespace . '\\' . $rest, '\\'));
    }
    if ($id === T_NAME_QUALIFIED || str_contains($raw, '\\')) {
        $parts = explode('\\', $raw);
        $first = strtolower(array_shift($parts));
        if (isset($aliases[$first])) {
            return $aliases[$first] . '\\' . strtolower(implode('\\', $parts));
        }
        return strtolower(ltrim($namespace . '\\' . $raw, '\\'));
    }
    $lower = strtolower($raw);
    if (isset($aliases[$lower])) {
        return $aliases[$lower];
    }
    return strtolower(ltrim($namespace . '\\' . $raw, '\\'));
}

function parse_use_statement(array $tokens, int &$i, array &$aliases): void
{
    ++$i; // consume 'use'
    $next = $tokens[$i][0] ?? 0;
    if ($next === T_FUNCTION || $next === T_CONST) {
        while (isset($tokens[$i]) && $tokens[$i][1] !== ';') {
            ++$i;
        }
        if (($tokens[$i][1] ?? null) !== ';') {
            throw new UnexpectedValueException('import');
        }
        ++$i;
        return;
    }
    while (isset($tokens[$i])) {
        if (!is_name_token($tokens[$i])) {
            throw new UnexpectedValueException('import');
        }
        $base = ltrim($tokens[$i++][1], '\\');
        if (($tokens[$i][0] ?? 0) === T_NS_SEPARATOR) {
            ++$i;
        }
        if (($tokens[$i][1] ?? null) === '{') {
            $groupTokens = capture_balanced($tokens, $i, '{', '}');
            $g = 0;
            while (isset($groupTokens[$g])) {
                if ($groupTokens[$g][0] === T_FUNCTION || $groupTokens[$g][0] === T_CONST) {
                    while (isset($groupTokens[$g]) && $groupTokens[$g][1] !== ',') {
                        ++$g;
                    }
                    if (($groupTokens[$g][1] ?? null) === ',') {
                        ++$g;
                    }
                    continue;
                }
                if (!is_name_token($groupTokens[$g])) {
                    throw new UnexpectedValueException('import');
                }
                $sub = ltrim($groupTokens[$g++][1], '\\');
                $fqn = rtrim($base, '\\') . '\\' . $sub;
                $parts = explode('\\', $fqn);
                $alias = end($parts);
                if (($groupTokens[$g][0] ?? 0) === T_AS) {
                    ++$g;
                    if (!isset($groupTokens[$g]) || $groupTokens[$g][0] !== T_STRING) {
                        throw new UnexpectedValueException('import');
                    }
                    $alias = $groupTokens[$g++][1];
                }
                $aliases[strtolower($alias)] = strtolower($fqn);
                if (($groupTokens[$g][1] ?? null) === ',') {
                    ++$g;
                } elseif (isset($groupTokens[$g])) {
                    throw new UnexpectedValueException('import');
                }
            }
        } else {
            $parts = explode('\\', $base);
            $alias = end($parts);
            if (($tokens[$i][0] ?? 0) === T_AS) {
                ++$i;
                if (!isset($tokens[$i]) || $tokens[$i][0] !== T_STRING) {
                    throw new UnexpectedValueException('import');
                }
                $alias = $tokens[$i++][1];
            }
            $aliases[strtolower($alias)] = strtolower($base);
        }
        if (($tokens[$i][1] ?? null) === ',') {
            ++$i;
            continue;
        }
        if (($tokens[$i][1] ?? null) === ';') {
            ++$i;
            return;
        }
        throw new UnexpectedValueException('import');
    }
    throw new UnexpectedValueException('import');
}

function parse_string_list_arg(array $argTokens): array
{
    $j = 0;
    if (($argTokens[0][1] ?? null) === '[') {
        $inner = capture_balanced($argTokens, $j, '[', ']');
    } elseif (($argTokens[0][0] ?? 0) === T_ARRAY && ($argTokens[1][1] ?? null) === '(') {
        $j = 1;
        $inner = capture_balanced($argTokens, $j, '(', ')');
    } else {
        throw new UnexpectedValueException('method-list');
    }
    if ($j !== count($argTokens)) {
        throw new UnexpectedValueException('method-list');
    }
    $items = split_arg_lists($inner);
    if ($items === []) {
        throw new UnexpectedValueException('method-list');
    }
    $result = [];
    foreach ($items as $item) {
        if (count($item) !== 1) {
            throw new UnexpectedValueException('method-list');
        }
        $result[] = parse_literal_string($item[0]);
    }
    return $result;
}

function parse_group_attributes(array $argTokens): array
{
    $j = 0;
    if (($argTokens[0][1] ?? null) === '[') {
        $inner = capture_balanced($argTokens, $j, '[', ']');
    } elseif (($argTokens[0][0] ?? 0) === T_ARRAY && ($argTokens[1][1] ?? null) === '(') {
        $j = 1;
        $inner = capture_balanced($argTokens, $j, '(', ')');
    } else {
        throw new UnexpectedValueException('group-attributes');
    }
    if ($j !== count($argTokens)) {
        throw new UnexpectedValueException('group-attributes');
    }
    $attrs = ['prefix' => null];
    foreach (split_arg_lists($inner) as $entry) {
        if (count($entry) < 3 || $entry[1][0] !== T_DOUBLE_ARROW) {
            throw new UnexpectedValueException('group-attributes');
        }
        $key = parse_literal_string($entry[0]);
        $valueTokens = array_slice($entry, 2);
        if ($key === 'prefix') {
            if (count($valueTokens) !== 1) {
                throw new UnexpectedValueException('prefix');
            }
            $attrs['prefix'] = parse_route_path_literal($valueTokens[0]);
        }
    }
    return $attrs;
}

/**
 * Extract the statement token body of a Route::group closure or arrow function.
 *
 * @return list<array{0: int, 1: string}>
 */
function parse_group_callback_body(array $tokens): array
{
    $j = 0;
    if (($tokens[$j][0] ?? 0) === T_STATIC) {
        ++$j;
    }
    if (($tokens[$j][0] ?? 0) === T_FUNCTION) {
        ++$j;
        skip_balanced($tokens, $j, '(', ')');
        if (($tokens[$j][0] ?? 0) === T_USE) {
            ++$j;
            skip_balanced($tokens, $j, '(', ')');
        }
        if (($tokens[$j][1] ?? null) === ':') {
            ++$j;
            while (isset($tokens[$j]) && $tokens[$j][1] !== '{') {
                ++$j;
            }
        }
        $body = capture_balanced($tokens, $j, '{', '}');
        if ($j !== count($tokens)) {
            throw new UnexpectedValueException('group');
        }
        return $body;
    }
    if (($tokens[$j][0] ?? 0) === T_FN) {
        ++$j;
        skip_balanced($tokens, $j, '(', ')');
        if (($tokens[$j][1] ?? null) === ':') {
            ++$j;
            while (isset($tokens[$j]) && $tokens[$j][0] !== T_DOUBLE_ARROW) {
                ++$j;
            }
        }
        if (($tokens[$j][0] ?? 0) !== T_DOUBLE_ARROW) {
            throw new UnexpectedValueException('group');
        }
        ++$j;
        $expr = array_slice($tokens, $j);
        if ($expr === []) {
            throw new UnexpectedValueException('group');
        }
        $expr[] = [0, ';'];
        return $expr;
    }
    throw new UnexpectedValueException('group');
}

function contains_router_registration(array $tokens, string $targetClass, array $aliases, string $namespace, array $methodsMap): bool
{
    static $routeMethods = [
        'group' => true, 'prefix' => true, 'match' => true, 'any' => true,
        'resource' => true, 'apiresource' => true, 'redirect' => true,
        'permanentredirect' => true, 'view' => true, 'fallback' => true,
        'middleware' => true, 'withoutmiddleware' => true, 'controller' => true,
        'name' => true, 'domain' => true,
    ];
    $count = count($tokens);
    for ($k = 0; $k < $count - 2; ++$k) {
        if (!is_name_token($tokens[$k]) || $tokens[$k + 1][0] !== T_DOUBLE_COLON) {
            continue;
        }
        if (resolve_php_class($tokens[$k], $aliases, $namespace) !== $targetClass) {
            continue;
        }
        $method = strtolower($tokens[$k + 2][1]);
        if (isset($methodsMap[$method]) || isset($routeMethods[$method])) {
            return true;
        }
    }
    return false;
}

function skip_statement_tokens(array $tokens, int &$i): array
{
    $start = $i;
    $paren = 0;
    $bracket = 0;
    $brace = 0;
    while (isset($tokens[$i])) {
        $tok = $tokens[$i];
        $text = $tok[1];
        if ($paren === 0 && $bracket === 0 && $brace === 0 && $text === ';') {
            ++$i;
            return array_slice($tokens, $start, $i - $start);
        }
        if ($text === '(') {
            ++$paren;
        } elseif ($text === ')') {
            --$paren;
        } elseif (token_opens($tok, '[')) {
            ++$bracket;
        } elseif ($text === ']') {
            --$bracket;
        } elseif (token_opens($tok, '{')) {
            ++$brace;
        } elseif ($text === '}') {
            --$brace;
        }
        ++$i;
    }
    return array_slice($tokens, $start, $i - $start);
}

function parse_router_chain(
    array $tokens,
    int &$i,
    object $binding,
    array $methodsMap,
    array &$aliases,
    string &$namespace,
    string $prefix,
    array &$routes
): void {
    static $safeModifiers = [
        'middleware' => true,
        'withoutmiddleware' => true,
        'excludedmiddleware' => true,
        'name' => true,
        'as' => true,
        'where' => true,
        'wherenumber' => true,
        'wherealpha' => true,
        'wherealphanumeric' => true,
        'whereuuid' => true,
        'whereulid' => true,
        'wherein' => true,
        'setwheres' => true,
        'defaults' => true,
        'can' => true,
        'controller' => true,
        'domain' => true,
        'namespace' => true,
        'scopebindings' => true,
        'withoutscopebindings' => true,
        'withtrashed' => true,
        'missing' => true,
        'block' => true,
    ];

    $i += 2; // consume receiver and '::'
    $chainPrefix = $prefix;
    $state = 'builder';
    $pendingRoutes = [];

    while (true) {
        if (!isset($tokens[$i]) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tokens[$i][1])) {
            throw new UnexpectedValueException('method');
        }
        $call = strtolower($tokens[$i++][1]);
        if (($tokens[$i][1] ?? null) !== '(') {
            throw new UnexpectedValueException('method');
        }
        $argSlice = capture_balanced($tokens, $i, '(', ')');
        $args = split_arg_lists($argSlice);

        if (isset($methodsMap[$call])) {
            if ($state !== 'builder' || count($args) < 2 || count($args[0]) !== 1) {
                throw new UnexpectedValueException('path');
            }
            $path = parse_route_path_literal($args[0][0]);
            $pendingRoutes[] = ['method' => $methodsMap[$call], 'path' => join_route_path($chainPrefix, $path)];
            $state = 'route';
        } elseif ($call === 'match') {
            if ($state !== 'builder' || count($args) < 3 || count($args[1]) !== 1) {
                throw new UnexpectedValueException('method');
            }
            $rawMethods = parse_string_list_arg($args[0]);
            $path = parse_route_path_literal($args[1][0]);
            $joined = join_route_path($chainPrefix, $path);
            foreach ($rawMethods as $rawMethod) {
                $mapped = $methodsMap[strtolower($rawMethod)] ?? null;
                if ($mapped === null) {
                    throw new UnexpectedValueException('method');
                }
                $pendingRoutes[] = ['method' => $mapped, 'path' => $joined];
            }
            $state = 'route';
        } elseif ($call === 'prefix') {
            if ($state !== 'builder' || count($args) !== 1 || count($args[0]) !== 1) {
                throw new UnexpectedValueException('prefix');
            }
            $segment = parse_route_path_literal($args[0][0]);
            $chainPrefix = join_route_path($chainPrefix, $segment);
        } elseif ($call === 'group') {
            if ($state !== 'builder') {
                throw new UnexpectedValueException('group');
            }
            $groupPrefix = $chainPrefix;
            if (count($args) === 1) {
                $body = parse_group_callback_body($args[0]);
            } elseif (count($args) === 2) {
                $attrs = parse_group_attributes($args[0]);
                if ($attrs['prefix'] !== null) {
                    $groupPrefix = join_route_path($groupPrefix, $attrs['prefix']);
                }
                $body = parse_group_callback_body($args[1]);
            } else {
                throw new UnexpectedValueException('group');
            }
            read_route_statements($body, $binding, $methodsMap, $aliases, $namespace, $groupPrefix, $routes);
            $state = 'group';
        } elseif (isset($safeModifiers[$call])) {
            if ($state !== 'builder' && $state !== 'route') {
                throw new UnexpectedValueException('registration');
            }
        } else {
            throw new UnexpectedValueException('method');
        }

        if (($tokens[$i][0] ?? 0) === T_OBJECT_OPERATOR) {
            ++$i;
            continue;
        }
        break;
    }

    if (($tokens[$i][1] ?? null) !== ';' || ($state !== 'route' && $state !== 'group')) {
        throw new UnexpectedValueException('registration');
    }
    ++$i;
    array_push($routes, ...$pendingRoutes);
}

function read_route_statements(
    array $tokens,
    object $binding,
    array $methodsMap,
    array &$aliases,
    string &$namespace,
    string $prefix,
    array &$routes
): void {
    $targetClass = strtolower(ltrim($binding->class, '\\'));
    $i = 0;
    $count = count($tokens);
    while ($i < $count) {
        $tok = $tokens[$i];
        $id = $tok[0];
        $text = $tok[1];

        if ($text === ';') {
            ++$i;
            continue;
        }

        // Skip leading attributes on declarations.
        if ($id === T_ATTRIBUTE) {
            while ($i < $count && $tokens[$i][0] === T_ATTRIBUTE) {
                skip_balanced($tokens, $i, '[', ']');
            }
            continue;
        }

        if ($id === T_DECLARE) {
            ++$i;
            skip_balanced($tokens, $i, '(', ')');
            if (($tokens[$i][1] ?? null) === ';') {
                ++$i;
            } elseif (($tokens[$i][1] ?? null) === '{') {
                $body = capture_balanced($tokens, $i, '{', '}');
                read_route_statements($body, $binding, $methodsMap, $aliases, $namespace, $prefix, $routes);
            }
            continue;
        }

        if ($id === T_NAMESPACE) {
            ++$i;
            $ns = '';
            if (isset($tokens[$i]) && is_name_token($tokens[$i])) {
                $ns = ltrim($tokens[$i++][1], '\\');
            }
            if (($tokens[$i][1] ?? null) === ';') {
                $namespace = $ns;
                ++$i;
            } elseif (($tokens[$i][1] ?? null) === '{') {
                $body = capture_balanced($tokens, $i, '{', '}');
                $innerAliases = $aliases;
                $innerNs = $ns;
                read_route_statements($body, $binding, $methodsMap, $innerAliases, $innerNs, $prefix, $routes);
            } else {
                throw new UnexpectedValueException('namespace');
            }
            continue;
        }

        if ($id === T_USE) {
            parse_use_statement($tokens, $i, $aliases);
            continue;
        }

        // Skip class / interface / trait / enum declarations cleanly.
        $isTypeStart = in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_FINAL, T_ABSTRACT], true)
            || (defined('T_ENUM') && $id === T_ENUM)
            || (defined('T_READONLY') && $id === T_READONLY);
        if ($isTypeStart) {
            while ($i < $count && !token_opens($tokens[$i], '{') && $tokens[$i][1] !== ';') {
                ++$i;
            }
            if ($i < $count && token_opens($tokens[$i], '{')) {
                skip_balanced($tokens, $i, '{', '}');
            } elseif ($i < $count) {
                ++$i;
            }
            continue;
        }

        // Skip named helper function definitions cleanly.
        if ($id === T_FUNCTION) {
            $nextIdx = $i + 1;
            if (($tokens[$nextIdx][1] ?? null) === '&'
                || (defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG') && ($tokens[$nextIdx][0] ?? 0) === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG)
                || (defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG') && ($tokens[$nextIdx][0] ?? 0) === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)) {
                ++$nextIdx;
            }
            if (isset($tokens[$nextIdx]) && $tokens[$nextIdx][0] === T_STRING) {
                $i = $nextIdx + 1;
                skip_balanced($tokens, $i, '(', ')');
                while ($i < $count && !token_opens($tokens[$i], '{') && $tokens[$i][1] !== ';') {
                    ++$i;
                }
                if ($i < $count && token_opens($tokens[$i], '{')) {
                    skip_balanced($tokens, $i, '{', '}');
                } elseif ($i < $count) {
                    ++$i;
                }
                continue;
            }
        }

        // Control-flow blocks: refuse honestly if they contain router registrations, otherwise skip.
        if (in_array($id, [T_IF, T_ELSEIF, T_ELSE, T_FOR, T_FOREACH, T_WHILE, T_DO, T_SWITCH, T_TRY, T_CATCH, T_FINALLY], true)) {
            $blockStart = $i++;
            if (in_array($id, [T_IF, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_CATCH], true)
                && ($tokens[$i][1] ?? null) === '(') {
                skip_balanced($tokens, $i, '(', ')');
            }
            if (($tokens[$i][1] ?? null) === '{') {
                skip_balanced($tokens, $i, '{', '}');
            } elseif (($tokens[$i][1] ?? null) === ':') {
                // Alternative syntax (if (...): ... endif;): reject if router registration anywhere after.
                $rest = array_slice($tokens, $blockStart);
                if (contains_router_registration($rest, $targetClass, $aliases, $namespace, $methodsMap)) {
                    throw new UnexpectedValueException('conditional-route');
                }
                $i = $count;
                continue;
            } elseif ($id !== T_DO) {
                skip_statement_tokens($tokens, $i);
            }
            $skipped = array_slice($tokens, $blockStart, $i - $blockStart);
            if (contains_router_registration($skipped, $targetClass, $aliases, $namespace, $methodsMap)) {
                throw new UnexpectedValueException('conditional-route');
            }
            continue;
        }

        // Router static registration or group chain.
        if (is_name_token($tok) && ($tokens[$i + 1][0] ?? 0) === T_DOUBLE_COLON
            && resolve_php_class($tok, $aliases, $namespace) === $targetClass) {
            parse_router_chain($tokens, $i, $binding, $methodsMap, $aliases, $namespace, $prefix, $routes);
            continue;
        }

        // Any other non-route statement (assignments, returns, RateLimiter::for, helper calls, etc.).
        $skipped = skip_statement_tokens($tokens, $i);
        if (contains_router_registration($skipped, $targetClass, $aliases, $namespace, $methodsMap)) {
            throw new UnexpectedValueException('unsupported-route-expression');
        }
    }
}

function validate_static_binding(mixed $binding): array
{
    if (!is_object($binding) || !is_string($binding->class ?? null) || $binding->class === ''
        || !is_object($binding->methods ?? null) || !is_array($binding->files ?? null)
        || $binding->files === []) {
        throw new UnexpectedValueException('incompatible-reader-binding');
    }
    foreach ($binding->files as $pattern) {
        if (!is_string($pattern) || $pattern === '') {
            throw new UnexpectedValueException('incompatible-reader-binding');
        }
    }
    $methodsMap = [];
    foreach (get_object_vars($binding->methods) as $phpMethod => $httpMethod) {
        if (!is_string($httpMethod) || !preg_match('/^[A-Z]+$/D', $httpMethod)) {
            throw new UnexpectedValueException('incompatible-reader-binding');
        }
        $methodsMap[strtolower((string) $phpMethod)] = $httpMethod;
    }
    return $methodsMap;
}

function validate_attribute_binding(mixed $binding): void
{
    if (!is_object($binding) || !is_string($binding->class ?? null) || $binding->class === ''
        || !is_array($binding->files ?? null) || $binding->files === []) {
        throw new UnexpectedValueException('invalid-attribute-binding');
    }
    foreach ($binding->files as $pattern) {
        if (!is_string($pattern) || $pattern === '') {
            throw new UnexpectedValueException('invalid-attribute-binding');
        }
    }
    if (isset($binding->path_arg) && (!is_string($binding->path_arg) || $binding->path_arg === '')) {
        throw new UnexpectedValueException('invalid-attribute-binding');
    }
    if (isset($binding->methods_arg) && (!is_string($binding->methods_arg) || $binding->methods_arg === '')) {
        throw new UnexpectedValueException('invalid-attribute-binding');
    }
    if (isset($binding->default_methods)) {
        if (!is_array($binding->default_methods) || $binding->default_methods === []) {
            throw new UnexpectedValueException('invalid-attribute-binding');
        }
        foreach ($binding->default_methods as $method) {
            if (!is_string($method) || !preg_match('/^[A-Z]+$/D', $method)) {
                throw new UnexpectedValueException('invalid-attribute-binding');
            }
        }
    }
}

function read_routes(array $tokens, object $binding): array
{
    $methodsMap = validate_static_binding($binding);
    $aliases = [];
    $namespace = '';
    $routes = [];
    read_route_statements($tokens, $binding, $methodsMap, $aliases, $namespace, '', $routes);
    return $routes;
}

function matches_binding_files(string $filePath, array $patterns): bool
{
    foreach ($patterns as $pattern) {
        if (str_ends_with($pattern, '/')) {
            if (str_starts_with($filePath, $pattern) && str_ends_with(strtolower($filePath), '.php')) {
                return true;
            }
        } elseif ($filePath === $pattern) {
            return true;
        }
    }
    return false;
}

/**
 * Extract syntactic PHP declarations (class, interface, trait, enum, function, method)
 * from a lexed PHP file for `source.declarations/v1`.
 *
 * @return list<array{path: string, kind: string, name: string}>
 */
function extract_declarations(string $path, array $tokens): array
{
    $declarations = [];
    $depth = 0;
    $scopes = [];
    $pendingScope = null;
    $count = count($tokens);

    for ($i = 0; $i < $count; ++$i) {
        $tok = $tokens[$i];
        $id = $tok[0];
        $text = $tok[1];

        if (token_opens($tok, '{')) {
            ++$depth;
            if ($pendingScope !== null) {
                $scopes[] = ['kind' => $pendingScope, 'depth' => $depth];
                $pendingScope = null;
            }
            continue;
        }
        if ($text === '}') {
            while ($scopes !== [] && end($scopes)['depth'] >= $depth) {
                array_pop($scopes);
            }
            if ($depth > 0) {
                --$depth;
            }
            continue;
        }
        if ($text === ';') {
            $pendingScope = null;
            continue;
        }

        if ($id === T_NAMESPACE) {
            $pendingScope = 'namespace';
            continue;
        }

        $typeKind = null;
        if ($id === T_CLASS) {
            $prevId = $i > 0 ? $tokens[$i - 1][0] : 0;
            if ($prevId === T_DOUBLE_COLON) {
                continue;
            }
            if ($prevId === T_NEW) {
                $pendingScope = 'anon';
                continue;
            }
            $typeKind = 'class';
        } elseif ($id === T_INTERFACE) {
            $typeKind = 'interface';
        } elseif ($id === T_TRAIT) {
            $typeKind = 'trait';
        } elseif (defined('T_ENUM') && $id === T_ENUM) {
            $typeKind = 'enum';
        }

        if ($typeKind !== null) {
            $next = $tokens[$i + 1] ?? null;
            if ($next !== null && $next[0] === T_STRING) {
                $declarations[] = ['path' => $path, 'kind' => $typeKind, 'name' => $next[1]];
                $pendingScope = 'type';
                ++$i;
            } else {
                $pendingScope = 'anon';
            }
            continue;
        }

        if ($id === T_FUNCTION) {
            $prevId = $i > 0 ? $tokens[$i - 1][0] : 0;
            if ($prevId === T_USE) {
                continue;
            }
            $nameIdx = $i + 1;
            if (($tokens[$nameIdx][1] ?? null) === '&'
                || (defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG') && ($tokens[$nameIdx][0] ?? 0) === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG)
                || (defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG') && ($tokens[$nameIdx][0] ?? 0) === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)) {
                ++$nameIdx;
            }
            $next = $tokens[$nameIdx] ?? null;
            if ($next !== null && $next[1] !== '(' && preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $next[1])) {
                $activeScope = $scopes !== [] ? end($scopes)['kind'] : null;
                if ($activeScope !== 'anon') {
                    $kind = $activeScope === 'type' ? 'method' : 'function';
                    $declarations[] = ['path' => $path, 'kind' => $kind, 'name' => $next[1]];
                }
                $pendingScope = 'callable';
                $i = $nameIdx;
            } else {
                $pendingScope = 'callable';
            }
            continue;
        }
    }

    return $declarations;
}

function evaluate_routes_for_bindings(
    array $files,
    object $bindings,
    array &$tokenCache,
    ?string $targetVersion
): array {
    $staticBinding = $bindings->{'php.static-router/v1'} ?? null;
    $attributeBinding = $bindings->{'php.attribute-router/v1'} ?? null;
    $instanceBinding = $bindings->{'php.instance-router/v1'} ?? null;
    $routes = [];
    if ($staticBinding !== null) {
        $methodsMap = validate_static_binding($staticBinding);
        foreach ($files as $file) {
            if (!matches_binding_files($file->path, $staticBinding->files)) {
                continue;
            }
            $tokens = $tokenCache[$file->path] ??= php_lex($file->content, $targetVersion);
            $aliases = [];
            $namespace = '';
            read_route_statements($tokens, $staticBinding, $methodsMap, $aliases, $namespace, '', $routes);
        }
    }
    if ($attributeBinding !== null) {
        validate_attribute_binding($attributeBinding);
        require_once __DIR__ . '/attribute-routes.php';
        foreach ($files as $file) {
            if (!matches_binding_files($file->path, $attributeBinding->files)) {
                continue;
            }
            $tokens = $tokenCache[$file->path] ??= php_lex($file->content, $targetVersion);
            array_push($routes, ...attribute_routes($tokens, $attributeBinding));
        }
    }
    if ($instanceBinding !== null) {
        require_once __DIR__ . '/instance-routes.php';
        [$profiles, $chain] = instance_profiles($instanceBinding);
        foreach ($files as $file) {
            if (!matches_binding_files($file->path, $instanceBinding->files)) {
                continue;
            }
            $tokens = $tokenCache[$file->path] ??= php_lex($file->content, $targetVersion);
            array_push($routes, ...instance_routes($tokens, $profiles, $chain));
        }
    }
    usort($routes, static fn(array $a, array $b): int =>
        [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);
    return $routes;
}

function contract_facts(object $input): object
{
    $targetVersion = null;
    if (isset($input->target_version)) {
        if (!supports_target_version($input->target_version)) {
            throw new UnexpectedValueException('target-version-unsupported');
        }
        $targetVersion = $input->target_version;
    }

    $files = $input->files ?? [];
    $tokenCache = [];

    if ($targetVersion !== null) {
        foreach ($files as $file) {
            if (str_ends_with(strtolower($file->path), '.php')) {
                $tokenCache[$file->path] = php_lex($file->content, $targetVersion);
            }
        }
    }

    $facts = new stdClass();
    if ($input->rules === []) {
        return $facts;
    }

    $declarations = null;
    $getDeclarations = static function () use (&$declarations, $files, &$tokenCache, $targetVersion): array {
        if ($declarations !== null) {
            return $declarations;
        }
        $sorted = $files;
        usort($sorted, static fn(object $a, object $b): int => strcmp($a->path, $b->path));
        $rows = [];
        foreach ($sorted as $file) {
            if (!str_ends_with(strtolower($file->path), '.php')) {
                continue;
            }
            $tokens = $tokenCache[$file->path] ??= php_lex($file->content, $targetVersion);
            foreach (extract_declarations($file->path, $tokens) as $decl) {
                $rows[] = $decl;
                if (count($rows) > 10000) {
                    throw new UnexpectedValueException('declaration-limit');
                }
            }
        }
        $declarations = $rows;
        return $declarations;
    };

    // Pre-evaluate every pack that declares its own route reader binding so
    // portable rules packs without PHP bindings can share component routes.
    $packRoutes = [];
    $sharedRoutes = [];
    $hasAnyRouteBinding = false;

    foreach ($input->rules as $index => $pack) {
        $bindings = $pack->rules->bindings ?? null;
        if (isset($bindings->{'php.static-router/v1'}) || isset($bindings->{'php.attribute-router/v1'})
            || isset($bindings->{'php.instance-router/v1'})) {
            $hasAnyRouteBinding = true;
            $extracted = evaluate_routes_for_bindings($files, $bindings, $tokenCache, $targetVersion);
            $packRoutes[$index] = $extracted;
            array_push($sharedRoutes, ...$extracted);
        }
    }
    usort($sharedRoutes, static fn(array $a, array $b): int =>
        [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

    foreach ($input->rules as $index => $pack) {
        $requires = $pack->rules->requires ?? [];
        if (!is_array($requires) || $requires === []) {
            throw new UnexpectedValueException('missing-requires');
        }
        $value = [];
        foreach ($requires as $capability) {
            if ($capability === 'http.routes/v1') {
                if (array_key_exists($index, $packRoutes)) {
                    $value['routes'] = $packRoutes[$index];
                } elseif ($hasAnyRouteBinding) {
                    $value['routes'] = $sharedRoutes;
                } else {
                    throw new UnexpectedValueException('missing-reader-binding');
                }
            } elseif ($capability === 'source.declarations/v1') {
                $value['declarations'] = $getDeclarations();
            } else {
                throw new UnexpectedValueException('unsupported-capability');
            }
        }
        $checks = new stdClass();
        foreach ($pack->rules->checks as $check) {
            $checks->{$check->id} = $value;
        }
        $facts->{$pack->id} = $checks;
    }

    return $facts;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $q = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
        if ($q->protocol !== 'lekalo/runtime/v1') {
            exit(2);
        }
        if ($q->operation === 'describe') {
            $result = [
                'id' => 'lekalo-php',
                'version' => '0.4.0',
                'capabilities' => ['http.routes/v1', 'source.declarations/v1'],
                'operations' => ['check', 'target.version'],
                'rules_api' => ['lekalo/contract-rules/v1'],
                'binding_apis' => ['php.static-router/v1', 'php.attribute-router/v1', 'php.instance-router/v1'],
            ];
        } elseif ($q->operation === 'target.version') {
            $version = $q->input->version ?? null;
            if (!is_string($version)) {
                exit(2);
            }
            $result = ['version' => $version, 'supported' => supports_target_version($version)];
        } elseif ($q->operation === 'check') {
            try {
                $result = ['state' => 'complete', 'facts' => contract_facts($q->input)];
            } catch (Throwable $e) {
                $result = ['state' => 'partial', 'facts' => new stdClass()];
            }
        } else {
            exit(2);
        }
        echo json_encode(['protocol' => $q->protocol, 'request_id' => $q->request_id, 'result' => $result], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        exit(2);
    }
}
