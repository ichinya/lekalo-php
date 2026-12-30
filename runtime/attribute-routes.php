<?php
declare(strict_types=1);

/**
 * Extract HTTP routes from PHP attribute-annotated controllers.
 * Supports real PHP classes with properties, constructors, helper/private/protected
 * methods, non-route attributes, flexible positional/named attribute arguments,
 * class-level route prefixes, invokable controllers, and customizable binding keys.
 */

function attr_parse_string_literal(array $token): string
{
    if ($token[0] !== T_CONSTANT_ENCAPSED_STRING) {
        throw new UnexpectedValueException('computed-route-argument');
    }
    $raw = $token[1];
    $quote = $raw[0];
    $inner = substr($raw, 1, -1);
    if ($quote === "'") {
        return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
    }
    if (preg_match('/\\\\(?![\\\\"])/', $inner)) {
        throw new UnexpectedValueException('computed-route-argument');
    }
    return str_replace(['\\"', '\\\\'], ['"', '\\'], $inner);
}

function attr_parse_path(array $valTokens): string
{
    if (count($valTokens) !== 1) {
        throw new UnexpectedValueException('computed-route-argument');
    }
    $path = attr_parse_string_literal($valTokens[0]);
    if (preg_match('/[\s\x00-\x1f\x7f]/', $path)) {
        throw new UnexpectedValueException('invalid-route-path');
    }
    return $path;
}

// Attribute loaders concatenate the class prefix and method path literally.
// Only leading slashes are canonicalized by the routing component.
function attr_route_path(string $prefix, string $path): string
{
    return '/' . ltrim($prefix . $path, '/');
}

/** @return list<string> */
function attr_parse_methods(array $valTokens): array
{
    if (count($valTokens) === 1 && $valTokens[0][0] === T_CONSTANT_ENCAPSED_STRING) {
        $method = attr_parse_string_literal($valTokens[0]);
        if (!preg_match('/^[A-Z]+$/D', $method)) {
            throw new UnexpectedValueException('invalid-method');
        }
        return [$method];
    }
    $j = 0;
    if (($valTokens[0][1] ?? null) === '[') {
        $inner = capture_balanced($valTokens, $j, '[', ']');
    } elseif (($valTokens[0][0] ?? 0) === T_ARRAY && ($valTokens[1][1] ?? null) === '(') {
        $j = 1;
        $inner = capture_balanced($valTokens, $j, '(', ')');
    } else {
        throw new UnexpectedValueException('computed-route-argument');
    }
    if ($j !== count($valTokens)) {
        throw new UnexpectedValueException('computed-route-argument');
    }
    $items = split_arg_lists($inner);
    if ($items === []) {
        throw new UnexpectedValueException('invalid-method');
    }
    $methods = [];
    foreach ($items as $item) {
        if (count($item) !== 1) {
            throw new UnexpectedValueException('computed-route-argument');
        }
        $method = attr_parse_string_literal($item[0]);
        if (!preg_match('/^[A-Z]+$/D', $method)) {
            throw new UnexpectedValueException('invalid-method');
        }
        $methods[] = $method;
    }
    return $methods;
}

/**
 * Parse one `#[...]` attribute group (which may contain multiple comma-separated attributes).
 *
 * @return list<array{token: array{0: int, 1: string}, args: ?list<array{0: int, 1: string}>}>
 */
function attr_parse_group(array $tokens, int &$i): array
{
    $inner = capture_balanced($tokens, $i, '[', ']');
    $out = [];
    $j = 0;
    $count = count($inner);
    while ($j < $count) {
        if (!is_name_token($inner[$j])) {
            throw new UnexpectedValueException('invalid-attribute');
        }
        $nameToken = $inner[$j++];
        $args = null;
        if (($inner[$j][1] ?? null) === '(') {
            $args = capture_balanced($inner, $j, '(', ')');
        }
        $out[] = ['token' => $nameToken, 'args' => $args];
        if (($inner[$j][1] ?? null) === ',') {
            ++$j;
        } elseif ($j < $count) {
            throw new UnexpectedValueException('invalid-attribute');
        }
    }
    return $out;
}

/**
 * Filter a list of collected attributes to those matching the bound route attribute class,
 * returning parsed `['path' => ?string, 'methods' => ?list<string>]` descriptors.
 *
 * @return list<array{path: ?string, methods: ?list<string>}>
 */
function attr_extract_route_descriptors(
    array $attributes,
    string $targetClass,
    array $imports,
    string $namespace,
    string $pathArg,
    string $methodsArg
): array {
    $matched = [];
    foreach ($attributes as $attr) {
        $resolved = resolve_php_class($attr['token'], $imports, $namespace);
        if ($resolved !== $targetClass) {
            continue;
        }
        $path = null;
        $methods = null;
        if ($attr['args'] !== null) {
            $args = split_arg_lists($attr['args']);
            $positional = 0;
            $seenNamed = false;
            foreach ($args as $arg) {
                if ($arg === []) {
                    continue;
                }
                $isNamed = count($arg) >= 3
                    && $arg[1][1] === ':'
                    && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $arg[0][1]);
                if ($isNamed) {
                    $seenNamed = true;
                    $name = $arg[0][1];
                    $valTokens = array_slice($arg, 2);
                    if ($name === $pathArg) {
                        if ($path !== null) {
                            throw new UnexpectedValueException('duplicate-route-argument');
                        }
                        $path = attr_parse_path($valTokens);
                    } elseif ($name === $methodsArg) {
                        if ($methods !== null) {
                            throw new UnexpectedValueException('duplicate-route-argument');
                        }
                        $methods = attr_parse_methods($valTokens);
                    }
                } else {
                    if ($seenNamed) {
                        throw new UnexpectedValueException('invalid-attribute-arguments');
                    }
                    if ($positional === 0) {
                        $path = attr_parse_path($arg);
                    } elseif ($positional === 6 && $methodsArg === 'methods') {
                        $methods = attr_parse_methods($arg);
                    }
                    ++$positional;
                }
            }
        }
        $matched[] = ['path' => $path, 'methods' => $methods];
    }
    return $matched;
}

function attr_skip_class_property_or_const(array $tokens, int &$i): void
{
    $count = count($tokens);
    $seenAssign = false;
    while ($i < $count) {
        $tok = $tokens[$i];
        $text = $tok[1];
        if ($text === ';') {
            ++$i;
            return;
        }
        if ($text === '=') {
            $seenAssign = true;
            ++$i;
            continue;
        }
        if ($text === '(') {
            skip_balanced($tokens, $i, '(', ')');
            continue;
        }
        if (token_opens($tok, '[')) {
            skip_balanced($tokens, $i, '[', ']');
            continue;
        }
        if (token_opens($tok, '{')) {
            skip_balanced($tokens, $i, '{', '}');
            if (!$seenAssign) {
                // PHP 8.4 property hooks block `{ get => ...; set => ...; }` ends the property.
                return;
            }
            continue;
        }
        ++$i;
    }
}

function attr_read_class_body(
    array $body,
    array $classDescriptors,
    bool $hasClassLevelRoute,
    string $targetClass,
    array $imports,
    string $namespace,
    string $pathArg,
    string $methodsArg,
    array $defaultMethods,
    array &$routes
): void {
    $i = 0;
    $count = count($body);
    $memberAttrs = [];
    while ($i < $count) {
        $tok = $body[$i];
        $id = $tok[0];
        $text = $tok[1];

        if ($text === ';') {
            ++$i;
            $memberAttrs = [];
            continue;
        }

        if ($id === T_ATTRIBUTE) {
            array_push($memberAttrs, ...attr_parse_group($body, $i));
            continue;
        }

        // Trait use inside class body: `use Foo;` or `use Foo { bar as baz; }`.
        if ($id === T_USE) {
            ++$i;
            while ($i < $count && $body[$i][1] !== ';' && !token_opens($body[$i], '{')) {
                ++$i;
            }
            if ($i < $count && token_opens($body[$i], '{')) {
                skip_balanced($body, $i, '{', '}');
            } elseif ($i < $count) {
                ++$i;
            }
            $memberAttrs = [];
            continue;
        }

        // Member modifiers (`public`, `protected`, `private`, `static`, `final`, `abstract`, `readonly`, `var`, PHP 8.4 asymmetric visibility).
        $visibility = 'public';
        while ($i < $count) {
            $mid = $body[$i][0];
            if ($mid === T_PUBLIC) {
                ++$i;
                if (($body[$i][1] ?? null) === '(') {
                    skip_balanced($body, $i, '(', ')');
                }
            } elseif ($mid === T_PROTECTED) {
                $visibility = 'protected';
                ++$i;
                if (($body[$i][1] ?? null) === '(') {
                    skip_balanced($body, $i, '(', ')');
                }
            } elseif ($mid === T_PRIVATE) {
                $visibility = 'private';
                ++$i;
                if (($body[$i][1] ?? null) === '(') {
                    skip_balanced($body, $i, '(', ')');
                }
            } elseif (in_array($mid, [T_STATIC, T_FINAL, T_ABSTRACT, T_VAR], true)
                || (defined('T_READONLY') && $mid === T_READONLY)) {
                ++$i;
            } else {
                break;
            }
        }

        if ($i >= $count) {
            break;
        }

        if ($body[$i][0] === T_CONST) {
            ++$i;
            attr_skip_class_property_or_const($body, $i);
            $memberAttrs = [];
            continue;
        }

        if ($body[$i][0] === T_FUNCTION) {
            ++$i;
            if (($body[$i][1] ?? null) === '&'
                || (defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG') && ($body[$i][0] ?? 0) === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG)
                || (defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG') && ($body[$i][0] ?? 0) === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)) {
                ++$i;
            }
            if (!isset($body[$i])) {
                throw new UnexpectedValueException('unsupported-controller');
            }
            $methodName = $body[$i++][1];
            skip_balanced($body, $i, '(', ')');
            while ($i < $count && !token_opens($body[$i], '{') && $body[$i][1] !== ';') {
                ++$i;
            }
            if ($i < $count && token_opens($body[$i], '{')) {
                skip_balanced($body, $i, '{', '}');
            } elseif ($i < $count) {
                ++$i;
            }

            $methodDescriptors = attr_extract_route_descriptors(
                $memberAttrs,
                $targetClass,
                $imports,
                $namespace,
                $pathArg,
                $methodsArg
            );
            $memberAttrs = [];

            if ($methodDescriptors !== [] && $visibility === 'public') {
                foreach ($classDescriptors as $classDesc) {
                    $classPath = $classDesc['path'] ?? '';
                    foreach ($methodDescriptors as $methodDesc) {
                        $methodPath = $methodDesc['path'];
                        if ($methodPath === null) {
                            if ($classPath === '') {
                                throw new UnexpectedValueException('missing-route-path');
                            }
                            $combined = attr_route_path($classPath, '');
                        } else {
                            if ($classPath === '' && !str_starts_with($methodPath, '/')) {
                                throw new UnexpectedValueException('relative-route');
                            }
                            $combined = attr_route_path($classPath, $methodPath);
                        }
                        $methods = $methodDesc['methods'] ?? $classDesc['methods'] ?? $defaultMethods;
                        foreach ($methods as $method) {
                            $routes[] = ['method' => $method, 'path' => $combined];
                        }
                    }
                }
            } elseif ($methodDescriptors === [] && $visibility === 'public'
                && strtolower($methodName) === '__invoke' && $hasClassLevelRoute) {
                foreach ($classDescriptors as $classDesc) {
                    if ($classDesc['path'] === null || $classDesc['path'] === '') {
                        throw new UnexpectedValueException('missing-route-path');
                    }
                    $methods = $classDesc['methods'] ?? $defaultMethods;
                    $combined = attr_route_path($classDesc['path'], '');
                    foreach ($methods as $method) {
                        $routes[] = ['method' => $method, 'path' => $combined];
                    }
                }
            }
            continue;
        }

        // Class property (typed or untyped, with optional default or PHP 8.4 hooks).
        attr_skip_class_property_or_const($body, $i);
        $memberAttrs = [];
    }
}

function attr_read_statements(
    array $tokens,
    string $targetClass,
    array $imports,
    string $namespace,
    string $pathArg,
    string $methodsArg,
    array $defaultMethods,
    array &$routes
): void {
    $i = 0;
    $count = count($tokens);
    $pendingAttrs = [];

    while ($i < $count) {
        $tok = $tokens[$i];
        $id = $tok[0];
        $text = $tok[1];

        if ($text === ';') {
            ++$i;
            $pendingAttrs = [];
            continue;
        }

        if ($id === T_ATTRIBUTE) {
            array_push($pendingAttrs, ...attr_parse_group($tokens, $i));
            continue;
        }

        if ($id === T_DECLARE) {
            ++$i;
            skip_balanced($tokens, $i, '(', ')');
            if (($tokens[$i][1] ?? null) === ';') {
                ++$i;
            } elseif (($tokens[$i][1] ?? null) === '{') {
                $body = capture_balanced($tokens, $i, '{', '}');
                attr_read_statements($body, $targetClass, $imports, $namespace, $pathArg, $methodsArg, $defaultMethods, $routes);
            }
            $pendingAttrs = [];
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
                $imports = [];
                ++$i;
            } elseif (($tokens[$i][1] ?? null) === '{') {
                $body = capture_balanced($tokens, $i, '{', '}');
                attr_read_statements($body, $targetClass, [], $ns, $pathArg, $methodsArg, $defaultMethods, $routes);
            } else {
                throw new UnexpectedValueException('unsupported-controller');
            }
            $pendingAttrs = [];
            continue;
        }

        if ($id === T_USE) {
            parse_use_statement($tokens, $i, $imports);
            $pendingAttrs = [];
            continue;
        }

        if (in_array($id, [T_FINAL, T_ABSTRACT], true) || (defined('T_READONLY') && $id === T_READONLY)) {
            ++$i;
            continue;
        }

        if ($id === T_CLASS) {
            ++$i;
            while ($i < $count && !token_opens($tokens[$i], '{')) {
                ++$i;
            }
            $body = capture_balanced($tokens, $i, '{', '}');
            $classDescriptors = attr_extract_route_descriptors(
                $pendingAttrs,
                $targetClass,
                $imports,
                $namespace,
                $pathArg,
                $methodsArg
            );
            $pendingAttrs = [];
            $hasClassLevelRoute = $classDescriptors !== [];
            if ($hasClassLevelRoute) {
                foreach ($classDescriptors as $desc) {
                    if ($desc['path'] !== null && !str_starts_with($desc['path'], '/')) {
                        throw new UnexpectedValueException('relative-route');
                    }
                }
            } else {
                $classDescriptors = [['path' => '', 'methods' => null]];
            }
            attr_read_class_body(
                $body,
                $classDescriptors,
                $hasClassLevelRoute,
                $targetClass,
                $imports,
                $namespace,
                $pathArg,
                $methodsArg,
                $defaultMethods,
                $routes
            );
            continue;
        }

        if (in_array($id, [T_INTERFACE, T_TRAIT], true) || (defined('T_ENUM') && $id === T_ENUM)) {
            ++$i;
            while ($i < $count && !token_opens($tokens[$i], '{')) {
                ++$i;
            }
            skip_balanced($tokens, $i, '{', '}');
            $pendingAttrs = [];
            continue;
        }

        if ($id === T_FUNCTION) {
            ++$i;
            if (($tokens[$i][1] ?? null) === '&'
                || (defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG') && ($tokens[$i][0] ?? 0) === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG)
                || (defined('T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG') && ($tokens[$i][0] ?? 0) === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)) {
                ++$i;
            }
            if (isset($tokens[$i]) && $tokens[$i][0] === T_STRING) {
                ++$i;
            }
            skip_balanced($tokens, $i, '(', ')');
            while ($i < $count && !token_opens($tokens[$i], '{') && $tokens[$i][1] !== ';') {
                ++$i;
            }
            if ($i < $count && token_opens($tokens[$i], '{')) {
                skip_balanced($tokens, $i, '{', '}');
            } elseif ($i < $count) {
                ++$i;
            }
            $pendingAttrs = [];
            continue;
        }

        // Skip any other top-level statement cleanly.
        skip_statement_tokens($tokens, $i);
        $pendingAttrs = [];
    }
}

function attribute_routes(array $tokens, object $binding): array
{
    $targetClass = strtolower(ltrim($binding->class, '\\'));
    $pathArg = is_string($binding->path_arg ?? null) && $binding->path_arg !== '' ? $binding->path_arg : 'path';
    $methodsArg = is_string($binding->methods_arg ?? null) && $binding->methods_arg !== '' ? $binding->methods_arg : 'methods';
    $defaultMethods = $binding->default_methods ?? ['GET'];

    $routes = [];
    attr_read_statements($tokens, $targetClass, [], '', $pathArg, $methodsArg, $defaultMethods, $routes);
    return $routes;
}
