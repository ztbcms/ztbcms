<?php

use app\api\middleware\ApiAuth;
use app\common\service\jwt\JwtService;
use think\App;
use think\facade\Config;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件
 * @param string $message   失败提示
 * @return void
 */
function assertApiAuthTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 断言严格相等
 *
 * @param mixed  $expected 期望值
 * @param mixed  $actual   实际值
 * @param string $message  失败提示
 * @return void
 */
function assertApiAuthSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' | expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true)
        );
    }
}

/**
 * 构造隔离的 ApiAuth 测试请求
 *
 * @param string $action          方法名
 * @param array  $skipAuthActions 跳过认证列表
 * @param array  $tryAuthActions  尝试认证列表
 * @param string $authHeader      Authorization 头
 * @return Request
 */
function buildApiAuthRequest(
    string $action,
    array $skipAuthActions,
    array $tryAuthActions,
    ?string $authHeader = null
): Request {
    $req = new Request();
    $req->setAction($action);
    $req->skipAuthActions = $skipAuthActions;
    $req->tryAuthActions = $tryAuthActions;
    $req->jwtScene = 'default';
    $req->jwtPurpose = '';
    $req->authorization = null;
    if ($authHeader !== null) {
        $req->withHeader(['Authorization' => $authHeader]);
    }
    return $req;
}

$originalJwtConfig = Config::get('jwt');
$exitCode = 0;

try {
    $jwtConfig = is_array($originalJwtConfig) ? $originalJwtConfig : ['scene' => []];
    $jwtConfig['scene']['default'] = array_merge($jwtConfig['scene']['default'] ?? [], [
        'secret_key' => 'test-api-auth-secret-key-202',
        'ttl' => 600,
    ]);
    Config::set($jwtConfig, 'jwt');

    $jwtService = new JwtService('default');
    $validToken = $jwtService->createToken([
        'uid' => 42,
        'user_type' => 'user',
        'exp' => time() + 600,
    ]);
    $apiAuth = new ApiAuth();
    $passNext = static function ($req) {
        return json([
            'status' => true,
            'code' => 200,
            'authorization' => $req->authorization ?? null,
        ]);
    };

    // 1. Reflection 检查 _checkActionMatch 可见性为 private
    $methodRef = new ReflectionMethod(ApiAuth::class, '_checkActionMatch');
    assertApiAuthTrue($methodRef->isPrivate(), '_checkActionMatch 必须为 private 方法');

    // 1.1 非字符串元素容错（PHP 8 下不得触发 strtolower TypeError）
    $methodRef->setAccessible(true);
    assertApiAuthSame(true, $methodRef->invoke($apiAuth, 'Index', [123, null, ['a'], 'index']), '含非字符串项时仍应正常匹配');
    assertApiAuthSame(false, $methodRef->invoke($apiAuth, 'other', [123, null, ['a']]), '全非字符串项应返回 false');

    // 2. 仅配置 $tryAuthActions
    $reqTryNoToken = buildApiAuthRequest('index', [], ['index']);
    $resTryNoToken = $apiAuth->handle($reqTryNoToken, $passNext)->getData();
    assertApiAuthSame(true, $resTryNoToken['status'] ?? false, 'tryAuth 无 token 应放行');
    assertApiAuthSame(null, $resTryNoToken['authorization'] ?? null, 'tryAuth 无 token 时 authorization 应为 null');

    $reqTryValid = buildApiAuthRequest('index', [], ['index'], 'Bearer ' . $validToken);
    $resTryValid = $apiAuth->handle($reqTryValid, $passNext)->getData();
    assertApiAuthSame(true, $resTryValid['status'] ?? false, 'tryAuth 有效 token 应放行');
    assertApiAuthSame(42, (int) ($resTryValid['authorization']['uid'] ?? 0), 'tryAuth 有效 token 应注入 uid=42');

    $reqTryInvalid = buildApiAuthRequest('index', [], ['index'], 'Bearer invalid.jwt.token');
    $reqTryInvalid->authorization = ['stale' => true];
    $resTryInvalid = $apiAuth->handle($reqTryInvalid, $passNext)->getData();
    assertApiAuthSame(true, $resTryInvalid['status'] ?? false, 'tryAuth 无效 token 应放行');
    assertApiAuthTrue(array_key_exists('authorization', $resTryInvalid), 'tryAuth 响应应包含 authorization 键');
    assertApiAuthSame(null, $resTryInvalid['authorization'], 'tryAuth 失败应清除脏 authorization');

    // 3. $tryAuthActions 与 $skipAuthActions 同时配置（含 ['*']）：$tryAuthActions 优先级更高
    $reqBoth = buildApiAuthRequest('index', ['index'], ['index'], 'Bearer ' . $validToken);
    $resBoth = $apiAuth->handle($reqBoth, $passNext)->getData();
    assertApiAuthSame(42, (int) ($resBoth['authorization']['uid'] ?? 0), '同时配置 skip 和 try 时应优先执行 tryAuth');

    $reqWildcardSkipTry = buildApiAuthRequest('index', ['*'], ['index'], 'Bearer ' . $validToken);
    $resWildcardSkipTry = $apiAuth->handle($reqWildcardSkipTry, $passNext)->getData();
    assertApiAuthSame(42, (int) ($resWildcardSkipTry['authorization']['uid'] ?? 0), 'skipAuth=[*] 时 tryAuth 指定 action 仍应注入登录态');

    $reqWildcardSkipOther = buildApiAuthRequest('publicPage', ['*'], ['index'], 'Bearer ' . $validToken);
    $resWildcardSkipOther = $apiAuth->handle($reqWildcardSkipOther, $passNext)->getData();
    assertApiAuthSame(null, $resWildcardSkipOther['authorization'] ?? null, 'skipAuth=[*] 下非 tryAuth action 应直接跳过不注入');

    // 4. 合法 Bearer 头变体在 auth 与 tryAuth 模式均应通过
    $validHeaders = [
        'Bearer ' . $validToken,
        'bearer ' . $validToken,
        'BEARER   ' . $validToken,
        '  Bearer  ' . $validToken . '  ',
    ];
    foreach ($validHeaders as $header) {
        $reqAuth = buildApiAuthRequest('profile', [], [], $header);
        $resAuth = $apiAuth->handle($reqAuth, $passNext)->getData();
        assertApiAuthSame(true, $resAuth['status'] ?? false, "auth 应接受合法 Bearer 头: {$header}");
        assertApiAuthSame(42, (int) ($resAuth['authorization']['uid'] ?? 0), "auth 应注入正确 uid: {$header}");

        $reqTry = buildApiAuthRequest('index', [], ['index'], $header);
        $resTry = $apiAuth->handle($reqTry, $passNext)->getData();
        assertApiAuthSame(42, (int) ($resTry['authorization']['uid'] ?? 0), "tryAuth 应接受合法 Bearer 头: {$header}");
    }

    // 5. 非法或缺失 Authorization 头在 auth 模式必须返回 401，在 tryAuth 模式不得注入
    $invalidHeaders = [
        null => '凭证不能为空',
        '' => '凭证不能为空',
        '   ' => '凭证不能为空',
        'Basic ' . $validToken => '凭证格式错误',
        'Token ' . $validToken => '凭证格式错误',
        'Bearer' => '凭证格式错误',
        'Bearer   ' => '凭证格式错误',
        'Bearer ' . $validToken . ' extra' => '凭证格式错误',
        'Bearer' . $validToken => '凭证格式错误',
    ];
    foreach ($invalidHeaders as $header => $expectedMsg) {
        $reqAuth = buildApiAuthRequest('profile', [], [], $header);
        $resAuth = $apiAuth->handle($reqAuth, $passNext)->getData();
        assertApiAuthSame(false, $resAuth['status'] ?? true, 'auth 应拒绝非法/缺失凭证: ' . var_export($header, true));
        assertApiAuthSame(401, (int) ($resAuth['code'] ?? 0), 'auth 拒绝时业务码应为 401: ' . var_export($header, true));
        assertApiAuthSame($expectedMsg, $resAuth['msg'] ?? '', 'auth 错误提示应符合预期: ' . var_export($header, true));

        $reqTry = buildApiAuthRequest('index', [], ['index'], $header);
        $resTry = $apiAuth->handle($reqTry, $passNext)->getData();
        assertApiAuthSame(true, $resTry['status'] ?? false, 'tryAuth 遇到非法/缺失凭证仍应放行: ' . var_export($header, true));
        assertApiAuthSame(null, $resTry['authorization'] ?? null, 'tryAuth 遇到非法/缺失凭证不应注入 authorization: ' . var_export($header, true));
    }

    // 6. README 文档核对：不再要求重复配置 $skipAuthActions
    $readme = (string) file_get_contents(dirname(__DIR__) . '/app/api/README.md');
    assertApiAuthTrue(
        strpos($readme, "protected \$skipAuthActions = ['index'];\n    protected \$tryAuthActions = ['index'];") === false,
        'README 示例不应再同时示范 $skipAuthActions 和 $tryAuthActions'
    );
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    Config::set($originalJwtConfig ?? [], 'jwt');
    restore_error_handler();
}

if ($exitCode === 0) {
    echo "api_auth_middleware_test passed\n";
}
exit($exitCode);
