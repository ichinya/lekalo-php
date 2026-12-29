<?php
declare(strict_types=1);

namespace Lekalo\Services\Discovery;

use InvalidArgumentException;
use JsonException;

// Match the host's decoded JSON without coercing numbers, strings or booleans.
// Object member order carries no meaning. Array order does.
function sameValue(mixed $left, mixed $right): bool
{
    if (gettype($left) !== gettype($right)) {
        return false;
    }
    if (!is_object($left) && !is_array($left)) {
        return $left === $right;
    }
    $right = (array) $right;
    if (count((array) $left) !== count($right)) {
        return false;
    }
    foreach ($left as $key => $value) {
        if (!array_key_exists($key, $right) || !sameValue($value, $right[$key])) {
            return false;
        }
    }
    return true;
}

function inspect(array $files): array
{
    if (count($files) > 10000) {
        throw new InvalidArgumentException('files-limit');
    }
    $out = ['gates' => [], 'hints' => [], 'managers' => [], 'manifests' => [], 'modules' => [],
        'names' => [], 'refused' => [], 'schema' => 'lekalo/discovery/v1', 'tools' => [], 'workspaces' => []];
    $paths = [];
    foreach ($files as $file) {
        if (!is_string($file->path ?? null)) {
            throw new InvalidArgumentException('path');
        }
        $paths[$file->path] = true;
    }
    foreach ($files as $file) {
        $path = $file->path;
        $slash = strrpos($path, '/');
        $directory = $slash === false ? '.' : substr($path, 0, $slash);
        $name = $slash === false ? $path : substr($path, $slash + 1);
        if ($name === 'composer.lock') {
            $out['managers'][] = ['detail' => 'composer', 'path' => $path];
        }
        if ($name !== 'composer.json') {
            continue;
        }
        $out['manifests'][] = ['detail' => 'php', 'path' => $path];
        $value = json_decode(is_string($file->content ?? null) ? $file->content : '', false, 128);
        if (json_last_error() !== JSON_ERROR_NONE || !sameValue($value, $file->value ?? null)) {
            $out['refused'][] = $path;
            $value = null;
        }
        $package = is_string($value->name ?? null) ? $value->name : null;
        $out['modules'][] = ['manifest' => $path, 'name' => $package, 'observe_when_scoped' => true,
            'path' => $directory, 'priority' => 20, 'standalone' => false];
        if ($package !== null) {
            $out['names'][] = ['name' => $package, 'path' => $path, 'priority' => 20, 'source' => 'composer.json#name'];
        }
        if (!is_object($value)) {
            continue;
        }
        foreach (['require', 'require-dev'] as $field) {
            if (!is_object($value->$field ?? null)) {
                continue;
            }
            foreach (['laravel/framework' => 'laravel', 'symfony/framework-bundle' => 'symfony'] as $key => $label) {
                if (property_exists($value->$field, $key)) {
                    $out['hints'][] = ['confidence' => 'high', 'field' => $field, 'kind' => 'framework',
                        'label' => $label, 'path' => $path];
                }
            }
        }
        // Only propose known script names. Never evaluate Composer commands.
        if (is_object($value->scripts ?? null)) {
            $gates = ['build' => 'build', 'check' => 'check', 'ci' => 'check', 'compile' => 'build', 'lint' => 'lint', 'test' => 'test'];
            foreach ($gates as $script => $gate) {
                if (property_exists($value->scripts, $script)) {
                    $out['gates'][] = ['command' => "composer $script", 'confidence' => 'high',
                        'evidence' => "$path#scripts.$script", 'gate' => $gate, 'source' => 'workflow'];
                }
            }
        }
        $artisan = substr($path, 0, -strlen('composer.json')) . 'artisan';
        if (isset($paths[$artisan])) {
            $out['gates'][] = ['command' => 'php artisan test', 'confidence' => 'medium',
                'evidence' => $artisan, 'gate' => 'test', 'source' => 'derived'];
        }
    }
    return $out;
}

try {
    $raw = stream_get_contents(STDIN, 8388609);
    if ($raw === false || strlen($raw) > 8388608) {
        throw new InvalidArgumentException('request-limit');
    }
    $request = json_decode($raw, false, 128, JSON_THROW_ON_ERROR);
    $id = $request->request_id ?? null;
    if (($request->protocol ?? null) !== 'lekalo/runtime/v1' || !is_string($id)
        || strlen($id) !== 71 || !str_starts_with($id, 'sha256:')) {
        throw new InvalidArgumentException('request-envelope');
    }
    $result = match ($request->operation ?? null) {
        'describe' => ['capabilities' => ['discovery/v1'], 'id' => 'lekalo-php-discovery',
            'operations' => ['discovery.describe', 'discovery.inspect'], 'rules_api' => [], 'version' => '0.1.0'],
        'discovery.describe' => ['files' => ['composer.json', 'composer.lock', 'artisan'],
            'reads' => ['composer.json'], 'schema' => 'lekalo/discovery/v1'],
        'discovery.inspect' => ($request->input->schema ?? null) === 'lekalo/discovery/v1'
            && is_array($request->input->files ?? null) ? inspect($request->input->files)
            : throw new InvalidArgumentException('operation-input'),
        default => throw new InvalidArgumentException('operation'),
    };
    echo json_encode(['protocol' => $request->protocol, 'request_id' => $id, 'result' => $result],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
} catch (InvalidArgumentException | JsonException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
