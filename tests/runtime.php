<?php
/**
 * Process-level checks for target versions, declarations, static, attribute
 * and instance routes, multi-reader packs and directory prefix matching.
 */
declare(strict_types=1);

$checks = 0;
$failed = [];

function check(bool $ok, string $label): void
{
    global $checks, $failed;
    ++$checks;
    if (!$ok) {
        $failed[] = $label;
        fwrite(STDERR, "FAIL {$label}\n");
    }
}

function invoke_runtime(string $operation, array $input = [], ?string $memoryLimit = null): array
{
    $script = dirname(__DIR__) . '/runtime/check.php';
    $request = [
        'protocol' => 'lekalo/runtime/v1',
        'request_id' => 'sha256:' . str_repeat('a', 64),
        'operation' => $operation,
        'input' => (object) $input,
    ];
    $command = [PHP_BINARY, '-n'];
    if ($memoryLimit !== null) {
        array_push($command, '-d', "memory_limit=$memoryLimit");
    }
    $command[] = $script;
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('runtime-spawn-failed');
    }
    fwrite($pipes[0], json_encode($request, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return [
        'code' => $code,
        'stdout' => (string) $stdout,
        'stderr' => (string) $stderr,
        'body' => $code === 0 ? json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR) : null,
    ];
}

function laravel_pack(string $id = 'lekalo-php-laravel', array $files = ['routes/web.php', 'routes/api.php']): array
{
    return [
        'id' => $id,
        'version' => '0.3.0',
        'digest' => 'sha256:' . str_repeat('1', 64),
        'rules' => [
            'schema' => 'lekalo/contract-rules/v1',
            'requires' => ['http.routes/v1'],
            'bindings' => [
                'php.static-router/v1' => [
                    'files' => $files,
                    'class' => 'Illuminate\\Support\\Facades\\Route',
                    'methods' => [
                        'get' => 'GET',
                        'post' => 'POST',
                        'put' => 'PUT',
                        'patch' => 'PATCH',
                        'delete' => 'DELETE',
                        'options' => 'OPTIONS',
                    ],
                ],
            ],
            'checks' => [['id' => 'routes-check', 'schema' => ['type' => 'object']]],
        ],
    ];
}

function symfony_pack(string $id = 'lekalo-php-symfony', array $files = ['src/Controller/'], array $extra = []): array
{
    return [
        'id' => $id,
        'version' => '0.1.0',
        'digest' => 'sha256:' . str_repeat('2', 64),
        'rules' => [
            'schema' => 'lekalo/contract-rules/v1',
            'requires' => ['http.routes/v1'],
            'bindings' => [
                'php.attribute-router/v1' => array_merge([
                    'class' => 'Symfony\\Component\\Routing\\Attribute\\Route',
                    'files' => $files,
                ], $extra),
            ],
            'checks' => [['id' => 'attr-routes', 'schema' => ['type' => 'object']]],
        ],
    ];
}

function decl_pack(string $id = 'php-declarations'): array
{
    return [
        'id' => $id,
        'version' => '0.1.0',
        'digest' => 'sha256:' . str_repeat('3', 64),
        'rules' => [
            'schema' => 'lekalo/contract-rules/v1',
            'requires' => ['source.declarations/v1'],
            'checks' => [['id' => 'decls', 'schema' => ['type' => 'object']]],
        ],
    ];
}

// --- 1. describe contract (strictly lekalo/runtime/v1 fields) ----------------

$desc = invoke_runtime('describe');
check($desc['code'] === 0 && $desc['stderr'] === '', 'describe exits cleanly');
$descResult = $desc['body']['result'] ?? [];
$descKeys = array_keys($descResult);
sort($descKeys);
check($descKeys === ['binding_apis', 'capabilities', 'id', 'operations', 'rules_api', 'version'], 'describe has strict protocol key set');
check($descResult['id'] === 'lekalo-php' && $descResult['version'] === '0.4.1', 'describe identity matches manifest');
check(in_array('http.routes/v1', $descResult['capabilities'], true), 'describe advertises http.routes/v1');
check(in_array('source.declarations/v1', $descResult['capabilities'], true), 'describe advertises source.declarations/v1');
check($descResult['operations'] === ['check', 'target.version'], 'describe advertises check and target.version');
check($descResult['binding_apis'] === ['php.static-router/v1', 'php.attribute-router/v1', 'php.instance-router/v1'], 'describe advertises PHP binding APIs');

// --- 2. target.version semantics ---------------------------------------------

$currentMinor = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$nextMinor = PHP_MAJOR_VERSION . '.' . (PHP_MINOR_VERSION + 1);
$supportedVersions = ['8.0', $currentMinor, PHP_VERSION];
if (PHP_MINOR_VERSION >= 4) {
    $supportedVersions = array_merge($supportedVersions, ['8.1', '8.2', '8.3', '8.4']);
}
foreach (array_unique($supportedVersions) as $ver) {
    $reply = invoke_runtime('target.version', ['version' => $ver]);
    check(
        $reply['code'] === 0 && ($reply['body']['result'] ?? null) === ['version' => $ver, 'supported' => true],
        "target.version accepts {$ver} on PHP " . PHP_VERSION
    );
}

$rejectedVersions = ['7.4', $nextMinor, '9.0', '99.0', '8', $currentMinor . '.999', '08.0', '8.0.x', '', 'invalid'];
foreach ($rejectedVersions as $ver) {
    $reply = invoke_runtime('target.version', ['version' => $ver]);
    check(
        $reply['code'] === 0 && ($reply['body']['result'] ?? null) === ['version' => $ver, 'supported' => false],
        "target.version rejects {$ver} on PHP " . PHP_VERSION
    );
}

// target_version=8.0 accepts valid PHP 8.0 code and rejects PHP 8.1+ enum/readonly tokens.
$php80Clean = invoke_runtime('check', [
    'component' => 'app',
    'target_version' => '8.0',
    'files' => [['path' => 'src/Clean.php', 'digest' => 'sha256:0', 'content' => "<?php\nfinal class Clean { public function ok(): string { return 'ok'; } }\n"]],
    'rules' => [decl_pack()],
]);
check(($php80Clean['body']['result']['state'] ?? null) === 'complete', 'target_version 8.0 accepts valid PHP 8.0 code');

$php80Enum = invoke_runtime('check', [
    'component' => 'app',
    'target_version' => '8.0',
    'files' => [['path' => 'src/Status.php', 'digest' => 'sha256:0', 'content' => "<?php\nenum Status: string { case Ok = 'ok'; }\n"]],
    'rules' => [decl_pack()],
]);
check(($php80Enum['body']['result']['state'] ?? null) === 'partial', 'target_version 8.0 rejects PHP 8.1 enum syntax');

$php80Readonly = invoke_runtime('check', [
    'component' => 'app',
    'target_version' => '8.0',
    'files' => [['path' => 'src/Dto.php', 'digest' => 'sha256:0', 'content' => "<?php\nclass Dto { public readonly string \$id; }\n"]],
    'rules' => [decl_pack()],
]);
check(($php80Readonly['body']['result']['state'] ?? null) === 'partial', 'target_version 8.0 rejects PHP 8.1 readonly syntax');

if (PHP_VERSION_ID >= 80100) {
    $php81Enum = invoke_runtime('check', [
        'component' => 'app',
        'target_version' => '8.1',
        'files' => [['path' => 'src/Status.php', 'digest' => 'sha256:0', 'content' => "<?php\nenum Status: string { case Ok = 'ok'; }\n"]],
        'rules' => [decl_pack()],
    ]);
    check(($php81Enum['body']['result']['state'] ?? null) === 'complete', 'target_version 8.1 accepts PHP 8.1 enum syntax');
}

// --- 3. Real-world Laravel static routes -------------------------------------

$laravelApi = <<<'PHP'
<?php
declare(strict_types=1);

use App\Http\Controllers\{UserController, OrderController};
use Illuminate\Support\Facades\Route;

// Helper function and non-route statements should be skipped cleanly.
function api_meta(): array {
    return ['v' => 1];
}
$meta = api_meta();

Route::get('/health', fn () => ['ok' => true])->name('health');

Route::get('/users', [UserController::class, 'index'])
    ->name('users.index')
    ->middleware('auth');

Route::post('/users', [UserController::class, 'store'])
    ->middleware(['auth', 'verified'])
    ->withoutMiddleware(['throttle'])
    ->name('users.store');

Route::prefix('/api')->group(function () {
    Route::middleware(['auth'])->prefix('/v1')->group(function () {
        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/{id}', [OrderController::class, 'show'])->where('id', '[0-9]+');
    });
});

Route::group(['prefix' => '/v2', 'middleware' => ['auth']], function () {
    Route::delete('/items/{id}', 'ItemController@destroy')->name('items.destroy');
});

Route::middleware('auth')->get('/profile', [UserController::class, 'profile']);
PHP;

$laravelReply = invoke_runtime('check', [
    'component' => 'api',
    'files' => [
        ['path' => 'routes/api.php', 'digest' => 'sha256:0', 'content' => $laravelApi],
    ],
    'rules' => [laravel_pack()],
]);
check(($laravelReply['body']['result']['state'] ?? null) === 'complete', 'real-world routes/api.php completes');
$extractedLaravel = $laravelReply['body']['result']['facts']['lekalo-php-laravel']['routes-check']['routes'] ?? [];
$expectedLaravel = [
    ['method' => 'GET', 'path' => '/api/v1/orders'],
    ['method' => 'GET', 'path' => '/api/v1/orders/{id}'],
    ['method' => 'GET', 'path' => '/health'],
    ['method' => 'GET', 'path' => '/profile'],
    ['method' => 'GET', 'path' => '/users'],
    ['method' => 'POST', 'path' => '/users'],
    ['method' => 'DELETE', 'path' => '/v2/items/{id}'],
];
check($extractedLaravel === $expectedLaravel, 'real-world Laravel routes, prefixes, groups, and chains extracted accurately');

$staticResult = static function (string $code): array {
    $reply = invoke_runtime('check', [
        'component' => 'api',
        'files' => [['path' => 'routes/api.php', 'content' => '<?php ' . $code]],
        'rules' => [laravel_pack()],
    ]);
    return $reply['body']['result']['facts']['lekalo-php-laravel']['routes-check']['routes'] ?? [];
};
$facade = 'use Illuminate\Support\Facades\Route; ';
$visible = 'Route::get("/visible", fn () => "ok"); ';
$hidden = 'Route::get("/hidden", fn () => "no"); ';
$onlyVisible = [['method' => 'GET', 'path' => '/visible']];
foreach (['return;', 'throw new Exception();', 'exit(1);'] as $stop) {
    check($staticResult($facade . $visible . $stop . $hidden) === $onlyVisible, "stop after {$stop}");
}
check($staticResult($facade . 'Route::group(function () { return; ' . $hidden . '});' . $visible) === $onlyVisible,
    'return in group stops only the callback');
check($staticResult('namespace One {' . $facade . $visible . 'return;} namespace Two {' . $facade . $hidden . '}')
    === $onlyVisible, 'return leaves the file across namespace blocks');
check($staticResult('namespace One; ' . $facade . 'namespace Two; class Route {} ' . $hidden
    . 'namespace Three; ' . $facade . $visible) === $onlyVisible, 'static aliases are local to a namespace');
check($staticResult('namespace One {' . $facade . $visible . '} namespace Two {class Route {} ' . $hidden . '}')
    === $onlyVisible, 'static aliases are local to a namespace block');

// Honest rejection of computed/dynamic route paths, prefixes, and conditional routes.
$badLaravelCases = [
    'conditional-return' => '<?php ' . $facade . 'if ($flag) { return; } ' . $hidden,
    'return-expression' => '<?php ' . $facade . 'return ' . $visible,
    'variable-path' => "<?php use Illuminate\\Support\\Facades\\Route; Route::get(\$path, fn () => 'ok');",
    'concat-path' => "<?php use Illuminate\\Support\\Facades\\Route; Route::get('/a' . '/b', fn () => 'ok');",
    'interpolated-path' => "<?php use Illuminate\\Support\\Facades\\Route; Route::get(\"/users/\$id\", fn () => 'ok');",
    'dynamic-prefix' => "<?php use Illuminate\\Support\\Facades\\Route; Route::prefix(\$p)->group(function () { Route::get('/x', fn () => 'ok'); });",
    'dynamic-group-prefix' => "<?php use Illuminate\\Support\\Facades\\Route; Route::group(['prefix' => \$p], function () { Route::get('/x', fn () => 'ok'); });",
    'conditional-route' => "<?php use Illuminate\\Support\\Facades\\Route; if (\$flag) { Route::get('/secret', fn () => 'ok'); }",
];
foreach ($badLaravelCases as $name => $src) {
    $res = invoke_runtime('check', [
        'component' => 'api',
        'files' => [['path' => 'routes/api.php', 'digest' => 'sha256:0', 'content' => $src]],
        'rules' => [laravel_pack()],
    ]);
    check(($res['body']['result']['state'] ?? null) === 'partial', "Laravel rejects {$name} honestly");
}

// --- 4. Real-world Symfony attribute controllers -----------------------------

$symfonyController = <<<'PHP'
<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\UserService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/v1')]
#[IsGranted('ROLE_USER')]
final class UserController extends AbstractController
{
    public const VERSION = 1;
    private string $tag = 'users';

    public function __construct(
        private UserService $users,
    ) {}

    #[Route('/users', name: 'users_list', methods: ['GET'])]
    #[IsGranted('ROLE_VIEW')]
    public function index(): JsonResponse
    {
        return $this->format($this->tag);
    }

    #[Route(methods: 'POST', path: '/users', name: 'users_create')]
    public function create(): JsonResponse
    {
        return $this->format('created');
    }

    #[Route('/users/{id}', 'users_show')]
    public function show(int $id): ?JsonResponse
    {
        return null;
    }

    private function format(string $label): JsonResponse
    {
        return new JsonResponse(['label' => $label]);
    }
}
PHP;

$invokableController = <<<'PHP'
<?php
namespace App\Controller;

use Symfony\Component\Routing\Attribute\Route;

#[Route('/health', methods: ['GET'])]
final class HealthController
{
    public function __invoke(): array
    {
        return ['status' => 'ok'];
    }
}
PHP;

$symfonyReply = invoke_runtime('check', [
    'component' => 'app',
    'files' => [
        ['path' => 'src/Controller/UserController.php', 'digest' => 'sha256:0', 'content' => $symfonyController],
        ['path' => 'src/Controller/HealthController.php', 'digest' => 'sha256:0', 'content' => $invokableController],
        ['path' => 'src/Controller/README.md', 'digest' => 'sha256:0', 'content' => '# ignore non-php'],
    ],
    'rules' => [symfony_pack()],
]);
check(($symfonyReply['body']['result']['state'] ?? null) === 'complete', 'real-world Symfony controllers complete');
$extractedSymfony = $symfonyReply['body']['result']['facts']['lekalo-php-symfony']['attr-routes']['routes'] ?? [];
$expectedSymfony = [
    ['method' => 'GET', 'path' => '/api/v1/users'],
    ['method' => 'POST', 'path' => '/api/v1/users'],
    ['method' => 'GET', 'path' => '/api/v1/users/{id}'],
    ['method' => 'GET', 'path' => '/health'],
];
check($extractedSymfony === $expectedSymfony, 'Symfony class prefix, constructors, helper methods, non-route attrs, and invokable controller work');

// Attribute paths keep the literal separator at the class/method boundary.
// A slash at the end of a route must survive both forms of registration.
$slashController = <<<'PHP'
<?php
use Symfony\Component\Routing\Attribute\Route;
#[Route('/api')]
final class ApiController
{
    #[Route('/health/')]
    public function health(): void {}
    #[Route('/')]
    public function index(): void {}
    #[Route('/reports//summary')]
    public function reports(): void {}
}
#[Route('/health/', methods: ['GET'])]
final class InvokableController
{
    public function __invoke(): void {}
}
PHP;
$slashReply = invoke_runtime('check', [
    'component' => 'app',
    'files' => [['path' => 'src/Controller/ApiController.php', 'digest' => 'sha256:0', 'content' => $slashController]],
    'rules' => [symfony_pack()],
]);
check(
    ($slashReply['body']['result']['facts']['lekalo-php-symfony']['attr-routes']['routes'] ?? []) === [
        ['method' => 'GET', 'path' => '/api/'],
        ['method' => 'GET', 'path' => '/api/health/'],
        ['method' => 'GET', 'path' => '/api/reports//summary'],
        ['method' => 'GET', 'path' => '/health/'],
    ],
    'attribute paths preserve trailing and interior slashes'
);

$attrImport = 'use Symfony\Component\Routing\Attribute\Route; ';
$localController = 'class Route {} class Local { #[Route("/hidden", methods: ["GET"])] public function get() {} }';
$realController = 'class Real { #[Route("/visible", methods: ["GET"])] public function get() {} }';
foreach ([
    'statement' => 'namespace One; ' . $attrImport . 'namespace Two; ' . $localController
        . ' namespace Three; ' . $attrImport . $realController,
    'block' => 'namespace One {' . $attrImport . $realController . '} namespace Two {' . $localController . '}',
] as $style => $source) {
    $reply = invoke_runtime('check', [
        'component' => 'api',
        'files' => [['path' => 'src/Controller/Example.php', 'content' => '<?php ' . $source]],
        'rules' => [symfony_pack()],
    ]);
    check(($reply['body']['result']['facts']['lekalo-php-symfony']['attr-routes']['routes'] ?? null) === $onlyVisible,
        "attribute aliases are local to a namespace {$style}");
}

// Custom attribute binding keys (`path_arg`, `methods_arg`, `default_methods`).
$customAttrSource = <<<'PHP'
<?php
use Acme\Http\Endpoint;

class RpcController
{
    #[Endpoint(uri: '/rpc/ping')]
    public function ping(): void {}

    #[Endpoint(verb: ['PUT', 'PATCH'], uri: '/rpc/item')]
    public function update(): void {}
}
PHP;
$customAttrReply = invoke_runtime('check', [
    'component' => 'rpc',
    'files' => [['path' => 'src/Rpc/RpcController.php', 'digest' => 'sha256:0', 'content' => $customAttrSource]],
    'rules' => [symfony_pack('acme-rpc', ['src/Rpc/'], [
        'class' => 'Acme\\Http\\Endpoint',
        'path_arg' => 'uri',
        'methods_arg' => 'verb',
        'default_methods' => ['POST'],
    ])],
]);
check(($customAttrReply['body']['result']['state'] ?? null) === 'complete', 'custom attribute binding keys complete');
check(
    ($customAttrReply['body']['result']['facts']['acme-rpc']['attr-routes']['routes'] ?? []) === [
        ['method' => 'PATCH', 'path' => '/rpc/item'],
        ['method' => 'PUT', 'path' => '/rpc/item'],
        ['method' => 'POST', 'path' => '/rpc/ping'],
    ],
    'custom path_arg, methods_arg, and default_methods honored'
);

if (PHP_VERSION_ID >= 80200) {
    $readonlyCtrl = "<?php\nuse Symfony\\Component\\Routing\\Attribute\\Route;\nfinal readonly class ReadonlyCtrl { #[Route('/ro')] public function index(): void {} }\n";
    $roReply = invoke_runtime('check', [
        'component' => 'app',
        'files' => [['path' => 'src/Controller/ReadonlyCtrl.php', 'digest' => 'sha256:0', 'content' => $readonlyCtrl]],
        'rules' => [symfony_pack()],
    ]);
    check(($roReply['body']['result']['facts']['lekalo-php-symfony']['attr-routes']['routes'] ?? []) === [['method' => 'GET', 'path' => '/ro']], 'PHP 8.2 readonly controller class supported');
}

// --- 5. Combined multi-reader packs + directory prefix + source.declarations/v1 ---

$declSource = <<<'PHP'
<?php
namespace App\Domain;

interface Auditable {
    public function auditId(): string;
}

trait HasTimestamps {
    public function touch(): void {}
}

function make_label(string $name): string {
    return "item:{$name}";
}

final class Order implements Auditable {
    use HasTimestamps;

    public function auditId(): string {
        $anon = new class {
            public function ignoredMethod(): void {}
        };
        $fn = function () { return 1; };
        return self::class;
    }
}
PHP;

$combinedReply = invoke_runtime('check', [
    'component' => 'hybrid',
    'files' => [
        ['path' => 'routes/api.php', 'digest' => 'sha256:0', 'content' => "<?php use Illuminate\\Support\\Facades\\Route; Route::get('/laravel', fn () => 'ok');"],
        ['path' => 'routes/admin.php', 'digest' => 'sha256:0', 'content' => "<?php use Illuminate\\Support\\Facades\\Route; Route::post('/admin', fn () => 'ok');"],
        ['path' => 'src/Controller/HealthController.php', 'digest' => 'sha256:0', 'content' => $invokableController],
        ['path' => 'src/Domain/Order.php', 'digest' => 'sha256:0', 'content' => $declSource],
    ],
    'rules' => [
        laravel_pack('laravel-api', ['routes/api.php']),
        laravel_pack('laravel-all', ['routes/']),
        symfony_pack('symfony-ctrl', ['src/Controller/']),
        decl_pack('php-decls'),
    ],
]);
check(($combinedReply['body']['result']['state'] ?? null) === 'complete', 'combined static + attribute + declarations packs complete without conflicting-reader');
$combinedFacts = $combinedReply['body']['result']['facts'] ?? [];
check(
    ($combinedFacts['laravel-api']['routes-check']['routes'] ?? []) === [['method' => 'GET', 'path' => '/laravel']],
    'laravel-api pack sees only routes/api.php'
);
check(
    ($combinedFacts['laravel-all']['routes-check']['routes'] ?? []) === [
        ['method' => 'POST', 'path' => '/admin'],
        ['method' => 'GET', 'path' => '/laravel'],
    ],
    'laravel-all pack matches routes/ directory prefix'
);
check(
    ($combinedFacts['symfony-ctrl']['attr-routes']['routes'] ?? []) === [['method' => 'GET', 'path' => '/health']],
    'symfony-ctrl pack sees only src/Controller/'
);
$orderDecls = array_values(array_filter(
    $combinedFacts['php-decls']['decls']['declarations'] ?? [],
    static fn (array $d): bool => $d['path'] === 'src/Domain/Order.php'
));
check(
    $orderDecls === [
        ['path' => 'src/Domain/Order.php', 'kind' => 'interface', 'name' => 'Auditable'],
        ['path' => 'src/Domain/Order.php', 'kind' => 'method', 'name' => 'auditId'],
        ['path' => 'src/Domain/Order.php', 'kind' => 'trait', 'name' => 'HasTimestamps'],
        ['path' => 'src/Domain/Order.php', 'kind' => 'method', 'name' => 'touch'],
        ['path' => 'src/Domain/Order.php', 'kind' => 'function', 'name' => 'make_label'],
        ['path' => 'src/Domain/Order.php', 'kind' => 'class', 'name' => 'Order'],
        ['path' => 'src/Domain/Order.php', 'kind' => 'method', 'name' => 'auditId'],
    ],
    'source.declarations/v1 extracts interface, trait, function, class, and method while skipping closures and anonymous classes'
);

// Instance routes use package-selected APIs. No names are inferred from the variable.
$instance = laravel_pack('instance');
$instance['rules']['bindings'] = ['php.instance-router/v1' => [
    'files' => ['config/routes.php', 'routes/'],
    'classes' => [
        'Example\\Router' => ['methods' => ['loadGet' => 'GET', 'load' => 2, 'run' => 'ignore']],
        'Example\\App' => ['min_args' => 2, 'methods' => ['get' => 'GET', 'map' => null]],
    ],
    'chain' => ['label' => 'metadata', 'only' => 'methods'],
]];
$shared = laravel_pack('shared');
unset($shared['rules']['bindings']);
$instanceResult = static function (string $code, array $pack) use ($shared): array {
    $reply = invoke_runtime('check', [
        'component' => 'app',
        'files' => [
            ['path' => 'config/routes.php', 'content' => '<?php ' . $code],
            ['path' => 'routes/site.php', 'content' => '<?php $r->loadGet("/unbound");'],
            ['path' => 'unrelated.php', 'content' => '<?php $r = new \Example\Router; $r->loadGet("/other");'],
        ],
        'rules' => [$pack, $shared],
    ]);
    return $reply['body']['result'] ?? [];
};
$result = $instanceResult(<<<'PHP'
namespace Site;
use Example\{Router as R, App};
$r = new R(false);
$r->loadGet('/health/')->label('h');
$r->load('/admin', 'Admin::index', ['PUT', 'POST']);
$r->load('/any', 'Any::index');
$r->loadGet('/update')->only('PATCH');
$a = new App();
$a->map('/upload', function () { $r->loadGet('/nested'); })->only(['POST']);
$r->run();
return $r;
PHP, $instance);
$expected = [
    ['method' => 'POST', 'path' => '/admin'],
    ['method' => 'PUT', 'path' => '/admin'],
    ['method' => 'GET', 'path' => '/health/'],
    ['method' => 'PATCH', 'path' => '/update'],
    ['method' => 'POST', 'path' => '/upload'],
];
foreach (['instance', 'shared'] as $name) {
    check(($result['facts'][$name]['routes-check']['routes'] ?? null) === $expected, "instance routes for {$name}");
}
$init = '$r = new \Example\Router(); ';
foreach ([
    'if' => 'if (true) { $debug = true; }',
    'elseif' => 'if ($flag) {} elseif ($other) { $debug = true; } else { $debug = false; }',
    'nested' => 'if ($flag) if ($nested) { $debug = true; }',
    'try' => 'try { log_debug(); } catch (Exception $e) { log_error($e); } finally {}',
    'loop' => 'foreach ($items as $item) { log_item($item); }',
] as $label => $prefix) {
    $result = $instanceResult($prefix . $init . '$r->loadGet("/visible");', $instance);
    check(($result['facts']['instance']['routes-check']['routes'] ?? null) === $onlyVisible,
        "instance assignment survives preceding {$label} block");
}
foreach ([
    'foreign class' => '$r = new Router; $r->loadGet("/health");',
    'different variable' => $init . '$other->loadGet("/health");',
    'reassignment' => $init . '$r = new Unrelated; $r->loadGet("/health");',
    'compound expression' => '$r = new \Example\Router() ?? null; $r->loadGet("/health");',
    'comment' => $init . '// $r->loadGet("/health");',
    'exit' => $init . 'exit(1); $r->loadGet("/health");',
    'return' => $init . 'return $r; $r->loadGet("/health");',
] as $label => $code) {
    $result = $instanceResult($code, $instance);
    check(($result['facts']['instance']['routes-check']['routes'] ?? null) === [], "no instance facts from {$label}");
}
foreach ([
    'dynamic path' => '$r->loadGet($path);',
    'named path' => '$r->loadGet(path: "/health");',
    'dynamic verb' => '$r->load("/health", null, [$method]);',
    'empty verbs' => '$r->load("/health", null, []);',
    'unmodelled mutation' => '$r->loadGet("/health"); $r->clear();',
    'unknown chain' => '$r->loadGet("/health")->rewrite();',
    'conditional' => 'if ($flag) { $r->loadGet("/health"); }',
    'alias' => '$other = $r; $other->loadGet("/health");',
    'missing handler' => '$app = new \Example\App; $app->get("/health");',
] as $label => $code) {
    $result = $instanceResult($init . $code, $instance);
    check(($result['state'] ?? null) === 'partial' && $result['facts'] === [], "partial instance routes on {$label}");
}
foreach ([
    ['files' => []],
    ['classes' => (object) []],
    ['classes' => ['C' => ['methods' => ['load' => 'invalid']]]],
    ['classes' => ['C' => ['methods' => ['get' => 'GET', 'GET' => 'POST']]]],
    ['chain' => ['only' => 'invalid']],
] as $invalidBinding) {
    $badPack = $instance;
    $badPack['rules']['bindings']['php.instance-router/v1'] = $invalidBinding + $instance['rules']['bindings']['php.instance-router/v1'];
    check(($instanceResult('', $badPack)['state'] ?? null) === 'partial', 'invalid instance profile rejected before scanning');
}

// Top-level declarations have no trailing semicolon. Their bodies are not
// registrations and must not consume the next assignment or router call.
$result = $instanceResult(<<<'PHP'
use Example\Router;
function &helper() { $r = new Router; $r->loadGet('/hidden'); return $r; }
$r = new Router();
#[Example]
final class Controller {
    public function hidden() { $r = new Router(); $r->loadGet('/nested'); }
}
$r->loadGet('/health');
PHP, $instance);
check(($result['facts']['instance']['routes-check']['routes'] ?? null) === [
    ['method' => 'GET', 'path' => '/health'],
], 'instance routes survive adjacent helper declarations');

$source = '<?php $r = new \Example\Router; $r->loadGet("/z"); $r->loadGet("/z");';
$files = [
    ['path' => 'config/routes.php', 'content' => $source],
    ['path' => 'routes/web.php', 'content' => '<?php use Illuminate\Support\Facades\Route; Route::post("/a", "save");'],
];
$mixed = invoke_runtime('check', [
    'files' => $files,
    'rules' => [$shared, $instance, laravel_pack()],
])['body']['result']['facts'] ?? [];
check(($mixed['shared']['routes-check']['routes'] ?? null) === [
    ['method' => 'POST', 'path' => '/a'],
    ['method' => 'GET', 'path' => '/z'],
    ['method' => 'GET', 'path' => '/z'],
], 'shared facts preserve duplicates and global order regardless of pack order');
check(count($mixed['instance']['routes-check']['routes'] ?? []) === 2, 'shared routes do not leak into bound packs');

$files[] = ['path' => 'src/Unrelated.PHP', 'content' => '<?php function unfinished('];
foreach ([[], [$instance]] as $packs) {
    $reply = invoke_runtime('check', ['target_version' => '8.0', 'files' => $files, 'rules' => $packs]);
    check(($reply['body']['result']['state'] ?? null) === 'partial', 'target version checks syntax outside bindings');
}
$reply = invoke_runtime('check', ['files' => $files, 'rules' => [$instance]]);
check(($reply['body']['result']['state'] ?? null) === 'complete', 'unrequested PHP files are not parsed');

$reply = invoke_runtime('check', [
    'target_version' => '8.0', 'rules' => [],
    'files' => [['path' => 'src/Unbound.php', 'content' => '<?php enum State { case Done; }']],
]);
check(($reply['body']['result']['state'] ?? null) === 'partial', 'version-only scan still rejects unsupported tokens');

// Combined route/target/declaration requests should fit in the child budget
// even when retaining all token streams would exceed it.
$files = [['path' => 'config/routes.php', 'content' => $source]];
for ($i = 399; $i >= 0; --$i) {
    $files[] = [
        'path' => sprintf('src/C%03d.php', $i),
        'content' => '<?php class C' . $i . ' { function save() {' . str_repeat('$item = $id + 123;', 100) . '} }',
    ];
}
$bulk = invoke_runtime('check', [
    'files' => $files, 'rules' => [$instance, decl_pack()], 'target_version' => '8.0',
], '32M');
$rows = $bulk['body']['result']['facts']['php-declarations']['decls']['declarations'] ?? [];
check(count($rows) === 800 && $rows[0]['name'] === 'C0' && $rows[798]['name'] === 'C399',
    'bounded token memory and stable declaration order across 401 files');
check(count($bulk['body']['result']['facts']['instance']['routes-check']['routes'] ?? []) === 2,
    'route facts remain intact during the bounded declaration scan');

fwrite(STDOUT, json_encode([
    'suite' => 'php-runtime',
    'checks' => $checks,
    'failures' => count($failed),
    'failed' => $failed,
]) . "\n");
exit($failed === [] ? 0 : 1);
