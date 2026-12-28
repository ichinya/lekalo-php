<?php
/** Issue #55. Run against the staged PHP and Laravel checkouts and recorded Mago output. */
declare(strict_types=1);

const FIXTURES = __DIR__ . '/../tests/fixtures/mago/toolchain';

function ensure(bool $condition, string $reason, string $detail = ''): void
{
    if (!$condition) {
        throw new RuntimeException($reason . "\n" . $detail);
    }
}

function report(array $fields): void
{
    echo json_encode(['ok' => true] + $fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
}

function readJson(string $path): array
{
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

function recording(string $name): array
{
    return readJson(FIXTURES . "/recording.$name.json");
}

/** File-backed descriptors avoid pipe deadlocks, including on Windows. */
function run(array $argv, string $cwd, string $input = '', int $seconds = 120): array
{
    $files = [tmpfile(), tmpfile(), tmpfile()];
    ensure(fwrite($files[0], $input) === strlen($input), 'write-stdin');
    rewind($files[0]);
    $process = @proc_open($argv, $files, $pipes, $cwd);
    ensure(is_resource($process), 'spawn', $argv[0]);
    $deadline = hrtime(true) + $seconds * 1_000_000_000;
    try {
        while (($status = proc_get_status($process))['running']) {
            if (hrtime(true) > $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException("timeout\n" . $argv[0]);
            }
            usleep(10000);
        }
        foreach ([1, 2] as $i) {
            rewind($files[$i]);
            ensure(fstat($files[$i])['size'] <= 1024 * 1024, 'output-limit', $argv[0]);
        }
        return [$status['exitcode'], stream_get_contents($files[1]), stream_get_contents($files[2])];
    } finally {
        proc_close($process);
        foreach ($files as $file) {
            fclose($file);
        }
    }
}

function findTool(string $key, string $fallback, ?string $version = null): ?string
{
    $override = getenv($key);
    foreach (explode(';', $override === false ? $fallback : $override) as $tool) {
        if ($tool === '') {
            continue;
        }
        try {
            [$exit, $stdout] = run([$tool, $version === null ? '-v' : '--version'], sys_get_temp_dir(), '', 30);
        } catch (RuntimeException) {
            continue;
        }
        if ($exit === 0 && ($version === null || trim($stdout) === "mago $version")) {
            return $tool;
        }
    }
    return null;
}

function sandbox(array $files, callable $work): mixed
{
    $root = sys_get_temp_dir() . '/lekalo-mago-' . bin2hex(random_bytes(12));
    ensure(mkdir($root, 0700), 'mkdir', $root);
    try {
        foreach ($files as $name => $bytes) {
            $path = "$root/$name";
            if (!is_dir(dirname($path))) {
                ensure(mkdir(dirname($path), 0700, true), 'mkdir', $name);
            }
            ensure(file_put_contents($path, $bytes) === strlen($bytes), 'write', $name);
        }
        return $work($root);
    } finally {
        $contents = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($contents, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isLink() || !$entry->isDir()) {
                unlink($entry->getPathname());
            } else {
                rmdir($entry->getPathname());
            }
        }
        rmdir($root);
    }
}

function request(string $operation, array $extra = []): string
{
    static $counter = 0;
    return json_encode([
        'protocol' => 'lekalo.target/v1', 'protocol_version' => '0.3.2',
        'operation' => $operation, 'request_id' => sprintf('req-%064d', ++$counter),
        'project_root' => '.',
    ] + $extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function exchange(array $adapter, string $input, string $cwd): array
{
    [$exit, $stdout, $stderr] = run($adapter, $cwd, $input, 60);
    ensure($exit === 0, 'exchange-crashed', substr($stderr, 0, 300));
    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
}

function checkStates(array $adapter, array $lock, array $ir): void
{
    $project = [
        'contract' => 'dev.lekalo.ir@0.2.16', 'definitions' => [], 'modelVersion' => '0.2.16',
        'modules' => [['description' => 'm', 'id' => 'm', 'kind' => 'module', 'version' => 1]],
        'project' => ['id' => 'p', 'kind' => 'project', 'version' => 1],
    ];
    $diagnostic = [
        'rule' => 'target.analysis.strict-types', 'original_code' => 'strict-types',
        'level' => 'warning', 'path' => 'app/Models/User.php', 'range' => ['start' => 0, 'end' => 5],
        'message' => 'Missing declare(strict_types=1).', 'producer' => 'mago',
    ];
    $states = ['ok', 'failed', 'incompatible'];
    foreach ($states as $state) {
        $digest = $state === 'incompatible' ? str_repeat('9', 64) : $lock['probe']['artifacts'][0]['binarySha256'];
        $receipt = [
            'schema' => 'lekalo/provider-evidence/v0.1.0', 'receipt_digest' => 'sha256:' . str_repeat('a', 64),
            'tool' => ['name' => 'mago', 'version' => $lock['tool']['version'], 'digest' => "sha256:$digest"],
            'completion' => $state === 'failed' ? ['status' => 'failed', 'exit_code' => 1]
                                              : ['status' => 'completed', 'exit_code' => 0],
            'input_manifest' => ['inputs' => [], 'source_digest' => 'sha256:' . str_repeat('c', 64)],
            'diagnostics' => $state === 'ok' ? [$diagnostic] : [],
            'symbols' => [], 'relations' => [], 'fixes' => [],
        ];
        $response = sandbox([
            $ir['ir_path'] => json_encode($project, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            '.lekalo/import/mago/receipt.json' => json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ], fn($cwd) => exchange($adapter, request('validate', $ir), $cwd));
        $valid = match ($state) {
            'ok' => $response['status'] === 'ok'
                && in_array($diagnostic['rule'], array_column($response['result']['findings'], 'code'), true),
            'failed' => $response['status'] === 'error' && $response['error']['code'] === 'analysis-failed'
                && $response['error']['class'] === 'infrastructure',
            'incompatible' => $response['status'] === 'error' && $response['error']['code'] === 'analysis-incompatible',
        };
        ensure($valid, "state-$state-wire", substr(json_encode($response), 0, 300));
        report(['step' => "state-$state", 'through' => 'artifact-stdin-stdout']);
    }
    report(['step' => 'validate-unavailable-staged', 'states' => $states]);
}

function fakeSuite(string $php, string $runtime, string $rules, array $lock, string $work): void
{
    $artifact = "$work/adapter.php";
    $build = [$php, '-n', "$runtime/build.php", '--runtime', $runtime, '--rules', $rules,
              '--id', 'lekalo-target-php-laravel', '--target', 'php-laravel', '--output', $artifact];
    [$exit, $stdout, $stderr] = run($build, $runtime);
    ensure($exit === 0, 'build-compose', $stderr ?: $stdout);
    $adapter = [$php, $artifact];
    $capabilities = exchange($adapter, request('describe'), $work)['capabilities'];
    ensure($capabilities['adapter']['id'] === 'lekalo-target-php-laravel', 'describe-identity');
    ensure($capabilities['capabilities']['verify.scenarios'] === 'full', 'scenarios-carried-by-scenario-gate');
    report(['step' => 'describe', 'adapter' => $capabilities['adapter']['version']]);

    $ir = ['ir_path' => '.lekalo/ir/planner.json'];
    $absent = exchange($adapter, request('validate', $ir), $work);
    ensure($absent['status'] === 'ok' && $absent['result']['findings'] === [], 'unavailable-validate');
    report(['step' => 'validate-unavailable', 'findings' => 0]);
    checkStates($adapter, $lock, $ir);
    foreach (['tests/protocol.php', 'tests/analyzer.php', 'tests/composition.php', 'tests/runtime.php'] as $suite) {
        [$exit, $stdout, $stderr] = run([$php, '-n', "$runtime/$suite"], $work);
        ensure($exit === 0, 'php-suite-failed', "$suite " . substr($stderr, 0, 300));
        $lines = explode("\n", trim($stdout));
        $summary = json_decode(end($lines), true, 512, JSON_THROW_ON_ERROR);
        ensure($summary['failures'] === 0, 'php-suite-failures', $suite);
        report(['step' => 'php-suite', 'suite' => $suite, 'checks' => $summary['checks']]);
    }
    [$exit, $stdout, $stderr] = run([...$build, '--check'], $runtime);
    ensure($exit === 0, 'build-check', $stderr ?: $stdout);
    $version = $lock['tool']['version'];
    ensure(str_contains(file_get_contents($artifact), "const MAGO_PINNED_TOOL_VERSION = '$version';"), 'lock-not-bundled');
    report(['step' => 'packaging', 'digest' => 'sha256:' . hash_file('sha256', $artifact)]);
    foreach (['lint', 'analyze', 'guard', 'sarif', 'fix-preview', 'rules'] as $name) {
        ensure(recording($name)['version'] === $version, 'fixture-pin-mismatch', $name);
    }
    report(['step' => 'recordings', 'fixtureRoot' => 'tests/fixtures/mago/toolchain']);
    $forbidden = request('validate', $ir + ['fix' => 'apply', 'apply' => true]);
    [$exit, $stdout] = run($adapter, $work, $forbidden, 60);
    ensure($exit > 0 && $stdout === '', 'apply-must-be-unrepresentable', "exit=$exit");
    report(['step' => 'no-apply-surface']);
    report(['gate' => 'mago-integration-fake']);
}

function realSuite(string $mago, string $version): void
{
    $config = file_get_contents(FIXTURES . '/mago.toml') . "\n";
    $violations = file_get_contents(FIXTURES . '/violations.php');
    $lint = ['mago.toml' => $config, 'src/violations.php' => $violations];
    $clean = ['mago.toml' => $config, 'src/project.php' => file_get_contents(FIXTURES . '/project.php')];
    $guardConfig = $config . <<<'TOML'

[guard.perimeter]
layering = ['Vendor\Core', 'Vendor\Framework']
[[guard.perimeter.rules]]
namespace = 'Vendor\Core'
permit = ['@native']
TOML;
    $guard = ['mago.toml' => $guardConfig . "\n",
              'src/guard-source.php' => file_get_contents(FIXTURES . '/guard-source.php')];
    $workspace = [$mago, '--workspace', '.'];
    $output = ['--reporting-format', 'json', '--reporting-target', 'stdout'];
    $analyze = $clean + ['src/broken.php' => "<?php\n\$x = \$undefined;\n"];
    foreach ([
        'lint' => [$lint, ['--only', 'strict-types', '--only', 'no-variable-variable']],
        'analyze' => [$analyze, []],
        'guard' => [$guard, []],
    ] as $name => [$files, $options]) {
        [$exit, $stdout] = sandbox($files, fn($cwd) => run([...$workspace, $name, ...$options, ...$output], $cwd));
        $expected = recording($name);
        ensure($exit === $expected['exitCode'], "$name-exit", (string) $exit);
        $codes = array_column(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['issues'], 'code');
        foreach ($expected['recordedFindings'] as $finding) {
            ensure(in_array($finding['code'], $codes, true), "$name-code-missing", $finding['code']);
        }
        if ($name === 'analyze') {
            report(['step' => 'analyze-json', 'exitCode' => $exit, 'codes' => $codes]);
            checkPreviews($workspace, $lint);
        } else {
            report(['step' => "$name-json", 'codes' => array_values(array_unique($codes))]);
        }
    }
    [$exit, $stdout] = sandbox($clean, fn($cwd) => run([$mago, 'lint', '--list-rules', '--json'], $cwd));
    ensure($exit === 0, 'rules-exit', (string) $exit);
    $rules = array_column(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR), 'code');
    foreach (recording('rules')['consumedRules'] as $rule) {
        ensure(in_array($rule['code'], $rules, true), 'rule-missing', $rule['code']);
    }
    report(['step' => 'rules', 'total' => count($rules)]);
    report(['gate' => 'mago-integration-real', 'tool' => 'mago', 'version' => $version]);
}

function checkPreviews(array $workspace, array $lint): void
{
    [, $stdout] = sandbox($lint, fn($cwd) => run([
        ...$workspace, 'lint', '--only', 'strict-types',
        '--reporting-format', 'sarif', '--reporting-target', 'stdout',
    ], $cwd));
    $results = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['runs'][0]['results'];
    ensure(in_array('strict-types', array_column($results, 'ruleId'), true), 'sarif-parity');
    foreach ($results as $result) {
        $path = $result['locations'][0]['physicalLocation']['artifactLocation']['uri'];
        ensure(str_starts_with($path, '/') || str_starts_with($path, '\\\\')
               || preg_match('/^[A-Za-z]:/', $path), 'sarif-uri', $path);
    }
    report(['step' => 'sarif-parity', 'results' => count($results)]);

    sandbox($lint, function ($cwd) use ($workspace, $lint) {
        [$exit] = run([...$workspace, 'lint', '--fix', '--dry-run', '--unsafe', '--only', 'strict-types'], $cwd);
        ensure(file_get_contents("$cwd/src/violations.php") === $lint['src/violations.php'], 'fix-preview-mutated');
        $expected = recording('fix-preview');
        ensure($exit === $expected['exitCode'], 'fix-exit', (string) $exit);
        report(['step' => 'fix-preview', 'mutated' => false, 'structuralEdits' => $expected['preview']['structuralEdits']]);
    });
}

try {
    $runtime = realpath(__DIR__ . '/../tests/external/lekalo-php');
    $rules = realpath(__DIR__ . '/../tests/external/lekalo-php-laravel');
    ensure($runtime !== false && $rules !== false, 'missing-packages');
    $lock = readJson("$runtime/mago-toolchain.lock.json");
    $php = findTool('LEKALO_PHP', PHP_BINARY);
    ensure($php !== null, 'php-missing', 'Install PHP >= 8.3 or set LEKALO_PHP');
    if (!in_array('--real', $argv, true)) {
        sandbox([], fn($work) => fakeSuite($php, $runtime, $rules, $lock, $work));
    } else {
        $version = $lock['tool']['version'];
        $mago = findTool('LEKALO_MAGO', 'mago', $version);
        if ($mago === null) {
            ensure(!in_array('--require-available', $argv, true), 'mago-missing',
                   'no Mago executable at the pinned version found (set LEKALO_MAGO)');
            report(['step' => 'real-suite', 'skipped' => true, 'reason' => 'mago-unavailable',
                    'detail' => 'a platform skip never counts as Mago acceptance']);
        } else {
            realSuite($mago, $version);
        }
    }
} catch (Throwable $exception) {
    [$reason, $detail] = array_pad(explode("\n", $exception->getMessage(), 2), 2, '');
    fwrite(STDERR, json_encode(['ok' => false, 'reason' => $reason, 'detail' => $detail],
                              JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT) . "\n");
    exit(1);
}
