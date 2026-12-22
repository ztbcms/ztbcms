<?php

declare(strict_types=1);

use app\common\middleware\Cors;
use think\App;
use think\facade\Config;
use think\facade\Env;
use think\Request;
use think\Response;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);
set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertCorsTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function makeCorsRequest(string $method, ?string $origin = null): Request
{
    $req = new Request();
    $req->setMethod($method);
    $headers = [];
    if ($origin !== null) {
        $headers['Origin'] = $origin;
    }
    $req->withHeader($headers);
    return $req;
}

$exitCode = 0;
$originalCorsConfig = Config::get('cors');
$envKeys = [
    'CORS_ALLOWED_ORIGINS',
    'CORS_ALLOW_CREDENTIALS',
    'CORS_MAX_AGE',
    'CORS_ALLOWED_METHODS',
    'CORS_ALLOWED_HEADERS',
    'CORS_EXPOSED_HEADERS',
];
$allEnvBefore = Env::get();
$originalEnvBackup = [];
foreach ($envKeys as $k) {
    $originalEnvBackup[$k] = is_array($allEnvBefore) && array_key_exists($k, $allEnvBefore) ? $allEnvBefore[$k] : null;
}

try {
    $rootPath = dirname(__DIR__);
    $corsConfigFile = $rootPath . '/config/cors.php';
    assertCorsTest(is_file($corsConfigFile), 'tp6/config/cors.php 必须存在');

    $defaultConfig = include $corsConfigFile;
    assertCorsTest($defaultConfig['allowed_origins'] === [], '默认 allowed_origins 必须为空数组（安全默认）');
    assertCorsTest($defaultConfig['allow_credentials'] === false, '默认 allow_credentials 必须为 false');

    $next = static function (Request $req): Response {
        return Response::create(['ok' => true], 'json', 200);
    };

    // 使用同一个 Cors 实例贯穿多请求，严格验证无实例状态污染
    $middleware = new Cors();

    // 1. 默认空配置：任意第三方 Origin 不得被反射，且不得下发 Allow-Credentials；无 Origin 不得输出 * + Allow-Credentials
    Config::set([
        'allowed_origins'   => [],
        'allow_credentials' => false,
    ], 'cors');

    $respEvilDefault = $middleware->handle(makeCorsRequest('GET', 'https://evil.example.com'), $next);
    assertCorsTest($respEvilDefault->getHeader('Access-Control-Allow-Origin') === null, '默认配置下不得反射任意 Origin');
    assertCorsTest($respEvilDefault->getHeader('Access-Control-Allow-Credentials') === null, '默认配置下不得下发 Allow-Credentials');

    $respNoOriginDefault = $middleware->handle(makeCorsRequest('GET', null), $next);
    assertCorsTest($respNoOriginDefault->getHeader('Access-Control-Allow-Origin') === null, '默认无 Origin 不得输出 *');
    assertCorsTest($respNoOriginDefault->getHeader('Access-Control-Allow-Credentials') === null, '默认无 Origin 不得输出 Allow-Credentials');

    // 2. 配置显式白名单 + allow_credentials=true
    Config::set([
        'allowed_origins'   => ['https://app.example.com/', 'https://admin.example.com:8443'],
        'allow_credentials' => true,
        'max_age'           => 7200,
        'allowed_methods'   => ['GET', 'POST', 'OPTIONS'],
        'allowed_headers'   => ['Authorization', 'Content-Type', '*'],
        'exposed_headers'   => ['X-Request-Id'],
    ], 'cors');

    // 2a. 命中白名单：反射 Origin、开启 Allow-Credentials、附加 Vary: Origin，且凭证模式下剔除 Allow-Headers 中的 '*'
    $respAllowed1 = $middleware->handle(makeCorsRequest('GET', 'https://app.example.com'), $next);
    assertCorsTest($respAllowed1->getHeader('Access-Control-Allow-Origin') === 'https://app.example.com', '命中白名单应反射对应 Origin');
    assertCorsTest($respAllowed1->getHeader('Access-Control-Allow-Credentials') === 'true', '命中白名单且开启凭证时应下发 Allow-Credentials: true');
    assertCorsTest($respAllowed1->getHeader('Vary') === 'Origin', '反射 Origin 必须附加 Vary: Origin');
    assertCorsTest($respAllowed1->getHeader('Access-Control-Allow-Headers') === 'Authorization, Content-Type', '带凭证响应应剔除 Allow-Headers 通配符 *');
    assertCorsTest($respAllowed1->getHeader('Access-Control-Expose-Headers') === 'X-Request-Id', '应下发配置的 Expose-Headers');
    assertCorsTest((int) $respAllowed1->getHeader('Access-Control-Max-Age') === 7200, '应下发配置的 Max-Age');

    // 2b. 同实例紧接恶意 Origin：不得残留上一个请求的 Origin（验证无实例状态污染）
    $respEvil = $middleware->handle(makeCorsRequest('GET', 'https://evil.example.com'), $next);
    assertCorsTest($respEvil->getHeader('Access-Control-Allow-Origin') === null, '非白名单 Origin 不得被反射或受上一请求状态污染');
    assertCorsTest($respEvil->getHeader('Access-Control-Allow-Credentials') === null, '非白名单 Origin 不得下发 Allow-Credentials');
    assertCorsTest($respEvil->getHeader('Vary') === 'Origin', '配置了显式白名单时应下发 Vary: Origin 防缓存污染');

    // 2c. 同实例紧接无 Origin 请求：不得残留上一个请求的 Origin
    $respNoOrigin = $middleware->handle(makeCorsRequest('GET', null), $next);
    assertCorsTest($respNoOrigin->getHeader('Access-Control-Allow-Origin') === null, '无 Origin 请求不得受上一请求状态污染');
    assertCorsTest($respNoOrigin->getHeader('Access-Control-Allow-Credentials') === null, '无 Origin 请求不得下发 Allow-Credentials');

    // 2d. 同实例处理另一个带端口白名单（大小写不敏感匹配）
    $respAllowed2 = $middleware->handle(makeCorsRequest('OPTIONS', 'HTTPS://ADMIN.EXAMPLE.COM:8443'), $next);
    assertCorsTest($respAllowed2->getCode() === 200, 'OPTIONS 预检应返回 200');
    assertCorsTest($respAllowed2->getHeader('Access-Control-Allow-Origin') === 'HTTPS://ADMIN.EXAMPLE.COM:8443', '带端口白名单应大小写不敏感匹配并原样反射');
    assertCorsTest($respAllowed2->getHeader('Access-Control-Allow-Credentials') === 'true', 'OPTIONS 预检命中白名单且启用凭证应下发 Allow-Credentials: true');
    assertCorsTest($respAllowed2->getHeader('Vary') === 'Origin', 'OPTIONS 预检应包含 Vary: Origin');

    // 2e. 非法 Origin（null、CRLF、带路径、子域伪装、非 http/https）一律拒绝
    $invalidOrigins = [
        'null',
        "https://app.example.com\r\nX-Injected: 1",
        'https://app.example.com/path',
        'https://app.example.com?a=1',
        'https://app.example.com.evil.com',
        'javascript://app.example.com',
        'https://user:pass@app.example.com',
    ];
    foreach ($invalidOrigins as $badOrigin) {
        $respBad = $middleware->handle(makeCorsRequest('GET', $badOrigin), $next);
        assertCorsTest($respBad->getHeader('Access-Control-Allow-Origin') === null, "非法 Origin 必须拒绝: {$badOrigin}");
        assertCorsTest($respBad->getHeader('Access-Control-Allow-Credentials') === null, "非法 Origin 不得下发凭证头: {$badOrigin}");
    }

    // 3. 显式白名单 + allow_credentials=false（含字符串 'false' 防误判）：反射 Origin 但不下发 Allow-Credentials
    Config::set([
        'allowed_origins'   => ['https://app.example.com'],
        'allow_credentials' => 'false',
        'max_age'           => '0',
    ], 'cors');
    $respNoCred = $middleware->handle(makeCorsRequest('GET', 'https://app.example.com'), $next);
    assertCorsTest($respNoCred->getHeader('Access-Control-Allow-Origin') === 'https://app.example.com', 'allow_credentials=false 时命中白名单仍应反射 Origin');
    assertCorsTest($respNoCred->getHeader('Access-Control-Allow-Credentials') === null, 'allow_credentials 为字符串 false 时不得下发 Allow-Credentials');
    assertCorsTest((int) $respNoCred->getHeader('Access-Control-Max-Age') === 0, 'max_age 为字符串 0 时应正确解析为 0');
    assertCorsTest($respNoCred->getHeader('Vary') === 'Origin', '反射 Origin 必须带 Vary: Origin');

    // 4. 通配 '*' 即使同时误配 allow_credentials=true，也禁止输出 Allow-Credentials 且不得反射任意 Origin
    Config::set([
        'allowed_origins'   => ['*'],
        'allow_credentials' => true,
    ], 'cors');
    $respWildcardWithOrigin = $middleware->handle(makeCorsRequest('GET', 'https://any.example.com'), $next);
    assertCorsTest($respWildcardWithOrigin->getHeader('Access-Control-Allow-Origin') === '*', '仅配置通配 * 时应返回 * 而非反射 Origin');
    assertCorsTest($respWildcardWithOrigin->getHeader('Access-Control-Allow-Credentials') === null, '返回 * 时严格禁止下发 Allow-Credentials');

    $respWildcardNoOrigin = $middleware->handle(makeCorsRequest('GET', null), $next);
    assertCorsTest($respWildcardNoOrigin->getHeader('Access-Control-Allow-Origin') === '*', '通配模式下无 Origin 可返回 *');
    assertCorsTest($respWildcardNoOrigin->getHeader('Access-Control-Allow-Credentials') === null, '通配模式下无 Origin 严格禁止下发 Allow-Credentials');

    // 5. Vary 头合并：不覆盖下游已有的 Vary 头，也不重复追加 Origin
    Config::set([
        'allowed_origins'   => ['https://app.example.com'],
        'allow_credentials' => false,
    ], 'cors');
    $nextWithVary = static function (Request $req): Response {
        return Response::create(['ok' => true], 'json', 200)->header(['Vary' => 'Accept-Encoding']);
    };
    $respMergedVary = $middleware->handle(makeCorsRequest('GET', 'https://app.example.com'), $nextWithVary);
    assertCorsTest($respMergedVary->getHeader('Vary') === 'Accept-Encoding, Origin', '应合并既有 Vary 头，实际: ' . (string) $respMergedVary->getHeader('Vary'));

    $nextWithOriginVary = static function (Request $req): Response {
        return Response::create(['ok' => true], 'json', 200)->header(['Vary' => 'Accept-Encoding, origin']);
    };
    $respDedupVary = $middleware->handle(makeCorsRequest('GET', 'https://app.example.com'), $nextWithOriginVary);
    assertCorsTest($respDedupVary->getHeader('Vary') === 'Accept-Encoding, origin', '已有 Vary: Origin 时不应重复追加');

    // 6. 验证 tp6/config/cors.php 环境变量覆盖
    Env::set('CORS_ALLOWED_ORIGINS', ' https://a.example.com , https://b.example.com:8443 ');
    Env::set('CORS_ALLOW_CREDENTIALS', 'true');
    Env::set('CORS_MAX_AGE', '1800');
    $envConfig = include $corsConfigFile;
    assertCorsTest($envConfig['allowed_origins'] === ['https://a.example.com', 'https://b.example.com:8443'], 'CORS_ALLOWED_ORIGINS 应正确解析');
    assertCorsTest($envConfig['allow_credentials'] === true, 'CORS_ALLOW_CREDENTIALS 应正确解析为 true');
    assertCorsTest($envConfig['max_age'] === 1800, 'CORS_MAX_AGE 应正确解析为 1800');

    // 7. 确认 api 应用中间件挂载 Cors
    $apiMiddlewares = include $rootPath . '/app/api/middleware.php';
    assertCorsTest(is_array($apiMiddlewares) && in_array(Cors::class, $apiMiddlewares, true), 'api 应用必须继续挂载 Cors 中间件');

    echo "common_cors_middleware_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_array($originalCorsConfig)) {
        Config::set($originalCorsConfig, 'cors');
    }
    foreach ($originalEnvBackup as $k => $v) {
        Env::set($k, $v);
    }
}

exit($exitCode);
