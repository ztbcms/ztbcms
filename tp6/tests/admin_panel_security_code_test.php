<?php

declare(strict_types=1);

use app\admin\controller\Checkcode;
use app\admin\controller\Login;
use app\admin\model\AdminUserModel;
use app\admin\model\OperationlogModel;
use app\admin\model\RoleModel;
use app\admin\service\AdminPanelSecurityService;
use app\admin\service\AdminUserService;
use app\common\libs\checkcode\Checkcode as CheckcodeGenerator;
use app\common\libs\helper\PasswordHelper;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);
set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertSecCode(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function bindSecRequest(App $app, string $method, string $controller, string $action, array $get = [], array $post = []): Request
{
    $req = new Request();
    $req->withServer([
        'REQUEST_METHOD' => strtoupper($method),
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
        'REQUEST_URI'    => "/admin/{$controller}/{$action}",
    ]);
    $req->setMethod(strtoupper($method));
    $req->setController($controller);
    $req->setAction($action);
    $req->withGet($get);
    $req->withPost($post);
    $app->instance('request', $req);
    return $req;
}

function removeSecDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            removeSecDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$tmpCacheDir = sys_get_temp_dir() . '/ztbcms_sec_code_test_' . getmypid() . '_' . uniqid('', true);
$originalAdminConfig = null;
$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->initialize();
    $app->http->name('admin');
    $app->setAppPath($app->getBasePath() . 'admin' . DIRECTORY_SEPARATOR);
    $originalAdminConfig = Config::get('admin');

    configureIsolatedTestFileCache($tmpCacheDir);
    Cache::clear();

    Config::set([
        'default'         => 'admin_sec_code_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'admin_sec_code_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL,
        info VARCHAR(128) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT NOT NULL
    )');
    Db::name('config')->insertAll([
        ['varname' => 'checkcode_type', 'info' => '验证码类型', 'groupid' => 1, 'value' => '1'],
        ['varname' => 'sitename', 'info' => '站点名称', 'groupid' => 1, 'value' => 'ZTBCMS'],
    ]);

    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::name('role')->insert(['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => RoleModel::STATUS_YES]);

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(64) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        email VARCHAR(128) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        avatar VARCHAR(255) NOT NULL DEFAULT "",
        phone VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        last_login_ip VARCHAR(64) NOT NULL DEFAULT "",
        last_login_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');
    $verify = 'xy98zw';
    Db::name('user')->insert([
        'id'       => 1,
        'username' => 'admin',
        'nickname' => '超管',
        'password' => PasswordHelper::hashPassword('SecretPass!123', $verify),
        'verify'   => $verify,
        'role_id'  => 1,
        'status'   => AdminUserModel::STATUS_ENABLE,
    ]);

    Db::execute('CREATE TABLE login_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        logintime INTEGER NOT NULL DEFAULT 0,
        loginip VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 0,
        password VARCHAR(64) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT ""
    )');

    // 1. 验证 Login::_vertify() 不再是 public 方法（防止暴露为外部可访问 Action）
    $vertifyRef = new ReflectionMethod(Login::class, '_vertify');
    assertSecCode($vertifyRef->isProtected(), 'Login::_vertify() 必须声明为 protected 而非 public');

    /** @var Login $loginCtrl */
    $loginCtrl = (new ReflectionClass(Login::class))->newInstanceWithoutConstructor();
    /** @var Checkcode $checkcodeCtrl */
    $checkcodeCtrl = (new ReflectionClass(Checkcode::class))->newInstanceWithoutConstructor();
    $securityService = AdminPanelSecurityService::getInstance();

    // 2. 严格比对测试：支持 "0"、拒绝 PHP 宽松比较等价串（"0e..."、"000123" vs "123"）以及数组/非字符串
    foreach ([
        ['configured' => '0', 'wrong' => ['', ' ', '00', 'false', ['0'], 0, false]],
        ['configured' => '0e123456', 'wrong' => ['0e999999', '0', '0E123456', ['0e123456']]],
        ['configured' => '000123', 'wrong' => ['123', ' 000123', '000123 ', 123]],
    ] as $case) {
        Config::set(['admin_panel_security_code' => $case['configured']], 'admin');
        assertSecCode($securityService->isEnabled() === true, "安全码 '{$case['configured']}' 必须被识别为已启用");
        assertSecCode($securityService->verifyProvidedCode($case['configured']) === true, "正确安全码 '{$case['configured']}' 应校验通过");
        foreach ($case['wrong'] as $wrongVal) {
            assertSecCode(
                $securityService->verifyProvidedCode($wrongVal) === false,
                "错误或宽松等价输入不得通过安全码 '{$case['configured']}' 校验: " . var_export($wrongVal, true)
            );
        }
    }

    // 3. 开启安全码后，未通过安全码校验时，Login::index / Checkcode::index / Login::doLogin 全链路必须拦截
    Config::set(['admin_panel_security_code' => '0e123456'], 'admin');
    Session::clear();

    // 3a. Login::index 未带 code 或带宽松等价串 0e999999 -> 返回 404 且不写入会话授权
    bindSecRequest($app, 'GET', 'Login', 'index', []);
    $respIndexMissing = $loginCtrl->index();
    assertSecCode($respIndexMissing instanceof Response && $respIndexMissing->getCode() === 404, '未携带安全码访问 Login::index 应返回 404');
    assertSecCode($securityService->hasValidSessionAccess() === false, '未携带安全码不得写入会话授权标记');

    bindSecRequest($app, 'GET', 'Login', 'index', ['code' => '0e999999']);
    $respIndexLoose = $loginCtrl->index();
    assertSecCode($respIndexLoose instanceof Response && $respIndexLoose->getCode() === 404, '宽松等价安全码访问 Login::index 应返回 404');

    // 3b. 未授权直接请求 Checkcode::index -> 返回 404，不输出图片也不生成验证码 Session
    bindSecRequest($app, 'GET', 'Checkcode', 'index', ['type' => 'verify']);
    $baseLevel = ob_get_level();
    ob_start();
    $respCheckDenied = $checkcodeCtrl->index();
    $capturedDenied = (string) ob_get_clean();
    while (ob_get_level() > $baseLevel) {
        ob_end_clean();
    }
    assertSecCode($respCheckDenied instanceof Response && $respCheckDenied->getCode() === 404, '未通过安全码校验直接访问 Checkcode::index 应返回 404');
    assertSecCode($capturedDenied === '', '未通过安全码校验时 Checkcode::index 不得输出图片内容');
    $verifySessionKey = md5('verify');
    assertSecCode(!Session::has($verifySessionKey), '未通过安全码校验时不得写入验证码会话');

    // 3c. 未授权直接向 Login::doLogin 提交正确账号密码与预先构造的验证码 -> 仍必须被 404 拦截，且不登录、不记登录日志
    Session::set($verifySessionKey, 'abcd');
    $validLoginPost = [
        'form' => [
            'username' => base64_encode(urlencode('admin')),
            'password' => base64_encode(urlencode('SecretPass!123')),
            'code'     => 'abcd',
        ],
    ];
    bindSecRequest($app, 'POST', 'Login', 'doLogin', [], $validLoginPost);
    $respDoLoginDenied = $loginCtrl->doLogin();
    assertSecCode($respDoLoginDenied->getCode() === 404, '未通过安全码校验调用 Login::doLogin 应返回 404');
    assertSecCode(($respDoLoginDenied->getData()['status'] ?? true) === false, '未通过安全码校验调用 Login::doLogin status 必须为 false');
    assertSecCode(AdminUserService::getInstance()->isLogin() === 0, '未通过安全码校验时不得建立登录会话');
    assertSecCode(Db::name('login_log')->count() === 0, '未通过安全码拦截时不应进入登录逻辑写入登录日志');

    // 4. 正确携带 ?code=0e123456 访问 Login::index -> 签发会话授权标记 -> Checkcode 与 doLogin 正常放行
    bindSecRequest($app, 'GET', 'Login', 'index', ['code' => '0e123456']);
    $respIndexOk = $loginCtrl->index();
    assertSecCode(!($respIndexOk instanceof Response && $respIndexOk->getCode() === 404), '正确安全码访问 Login::index 应正常渲染登录页');
    assertSecCode($securityService->hasValidSessionAccess() === true, '正确安全码访问 Login::index 后应写入有效会话授权标记');

    // 4a. 同一会话访问 Checkcode::index 应输出合法 PNG 验证码
    bindSecRequest($app, 'GET', 'Checkcode', 'index', ['type' => 'verify', 'code_len' => 4, 'width' => 130, 'height' => 50]);
    $baseLevel = ob_get_level();
    ob_start();
    ob_start();
    $checkcodeCtrl->index();
    $png = (string) ob_get_contents();
    while (ob_get_level() > $baseLevel) {
        ob_end_clean();
    }
    assertSecCode(strncmp($png, "\x89PNG\r\n\x1a\n", 8) === 0, '已授权会话请求 Checkcode::index 应输出合法 PNG 验证码');
    $generatedCode = Session::get($verifySessionKey);
    assertSecCode(is_string($generatedCode) && strlen($generatedCode) === 4, '已授权会话请求 Checkcode::index 应写入验证码到 Session');

    // 4b. 若运维轮换安全码，旧会话标记立即失效，Checkcode 与 doLogin 均重新拦截
    Config::set(['admin_panel_security_code' => 'rotated-new-secret'], 'admin');
    assertSecCode($securityService->hasValidSessionAccess() === false, '安全码轮换后旧会话标记必须立即失效');

    bindSecRequest($app, 'GET', 'Checkcode', 'index', ['type' => 'verify']);
    $respCheckAfterRotate = $checkcodeCtrl->index();
    assertSecCode($respCheckAfterRotate instanceof Response && $respCheckAfterRotate->getCode() === 404, '安全码轮换后旧会话访问 Checkcode::index 必须返回 404');

    bindSecRequest($app, 'POST', 'Login', 'doLogin', [], [
        'form' => [
            'username' => base64_encode(urlencode('admin')),
            'password' => base64_encode(urlencode('SecretPass!123')),
            'code'     => $generatedCode,
        ],
    ]);
    $respAfterRotate = $loginCtrl->doLogin();
    assertSecCode($respAfterRotate->getCode() === 404, '安全码轮换后旧会话提交 doLogin 必须被拒绝');

    // 4c. 切回当前安全码后，Login::doLogin 登录成功；登录后旧安全码标记被清除，且已登录管理员也不得绕过安全码调用 Checkcode
    Config::set(['admin_panel_security_code' => '0e123456'], 'admin');
    assertSecCode($securityService->hasValidSessionAccess() === true, '安全码一致时会话授权应有效');
    bindSecRequest($app, 'POST', 'Login', 'doLogin', [], [
        'form' => [
            'username' => base64_encode(urlencode('admin')),
            'password' => base64_encode(urlencode('SecretPass!123')),
            'code'     => $generatedCode,
        ],
    ]);
    $respLoginOk = $loginCtrl->doLogin();
    assertSecCode(($respLoginOk->getData()['status'] ?? false) === true, '安全码与验证码均有效时 Login::doLogin 应登录成功，实际: ' . json_encode($respLoginOk->getData()));
    assertSecCode(AdminUserService::getInstance()->isLogin() === 1, '登录成功后应建立管理员会话');
    assertSecCode(!Session::has(AdminPanelSecurityService::SESSION_KEY), '登录成功后 Session 重置应自动清理登录前安全码标记');

    // 已登录但无安全码授权标记时访问 Checkcode::index 必须同样被 404 拦截（杜绝已登录例外绕过）
    bindSecRequest($app, 'GET', 'Checkcode', 'index', ['type' => 'verify']);
    $respLoggedInNoSec = $checkcodeCtrl->index();
    assertSecCode($respLoggedInNoSec instanceof Response && $respLoggedInNoSec->getCode() === 404, '已登录但未持安全码授权时访问 Checkcode::index 必须返回 404');

    // 4d. 显式透传 security_code（含顶层 POST 参数与 form[security_code]）及安全码为 "0" 的完整登录闭环
    AdminUserService::getInstance()->logout();
    Session::clear();
    Config::set(['admin_panel_security_code' => '0'], 'admin');
    bindSecRequest($app, 'GET', 'Checkcode', 'index', ['type' => 'verify', 'security_code' => '0']);
    $baseLevel = ob_get_level();
    ob_start();
    ob_start();
    $checkcodeCtrl->index();
    $pngByParam = (string) ob_get_contents();
    while (ob_get_level() > $baseLevel) {
        ob_end_clean();
    }
    assertSecCode(strncmp($pngByParam, "\x89PNG\r\n\x1a\n", 8) === 0, '安全码为 "0" 且显式携带 security_code=0 调用 Checkcode 应放行');
    $code2 = (string) Session::get($verifySessionKey);

    bindSecRequest($app, 'POST', 'Login', 'doLogin', [], [
        'security_code' => '0',
        'form'          => [
            'username' => base64_encode(urlencode('admin')),
            'password' => base64_encode(urlencode('SecretPass!123')),
            'code'     => $code2,
        ],
    ]);
    $respByParam = $loginCtrl->doLogin();
    assertSecCode(($respByParam->getData()['status'] ?? false) === true, '安全码为 "0" 且顶层 POST 携带 security_code=0 调用 doLogin 应成功');

    // 4e. 篡改 Session 安全码摘要应被拒绝；错误安全码访问 Login::index 应撤销原会话授权标记
    AdminUserService::getInstance()->logout();
    Session::clear();
    Config::set(['admin_panel_security_code' => '0e123456'], 'admin');
    Session::set(AdminPanelSecurityService::SESSION_KEY, 'tampered-digest-value');
    assertSecCode($securityService->hasValidSessionAccess() === false, '篡改 Session 摘要值必须被拒绝');

    $securityService->grantSessionAccess();
    $storedDigest = Session::get(AdminPanelSecurityService::SESSION_KEY);
    assertSecCode(is_string($storedDigest) && $storedDigest !== '0e123456' && strlen($storedDigest) === 64, 'Session 中应存储 SHA-256 摘要而非明文安全码');
    assertSecCode($securityService->hasValidSessionAccess() === true, '前置会话授权应有效');
    bindSecRequest($app, 'GET', 'Login', 'index', ['code' => 'wrong-code']);
    $respRevoke = $loginCtrl->index();
    assertSecCode($respRevoke instanceof Response && $respRevoke->getCode() === 404, '错误安全码访问 Login::index 应返回 404');
    assertSecCode($securityService->hasValidSessionAccess() === false, '错误安全码访问 Login::index 后必须撤销原会话授权标记');

    // 5. 操作日志脱敏与排除验证码 POST 请求验证
    assertSecCode(OperationlogModel::isSensitiveKey('security_code') === true, 'OperationlogModel 必须将 security_code 识别为敏感字段');
    assertSecCode(OperationlogModel::isSensitiveKey('admin_panel_security_code') === true, 'OperationlogModel 必须将 admin_panel_security_code 识别为敏感字段');
    $sanitized = OperationlogModel::sanitizeParams([
        'security_code' => 'top-secret-999',
        'form'          => ['security_code' => 'nested-secret-888', 'username' => 'admin'],
    ]);
    assertSecCode(($sanitized['security_code'] ?? '') === OperationlogModel::SENSITIVE_MASK, '顶层 security_code 必须被脱敏');
    assertSecCode(($sanitized['form']['security_code'] ?? '') === OperationlogModel::SENSITIVE_MASK, '嵌套 form[security_code] 必须被脱敏');

    bindSecRequest($app, 'POST', 'Checkcode', 'index', [], ['security_code' => '0e123456']);
    assertSecCode(OperationlogModel::record(response('', 404)) === false, 'Checkcode POST 请求不得写入操作日志');

    // 6. 未配置安全码（空串 ''）时三个入口均按原流程正常放行
    Config::set(['admin_panel_security_code' => ''], 'admin');
    Session::clear();
    assertSecCode($securityService->isEnabled() === false, '安全码为空串时应视为未启用');
    bindSecRequest($app, 'GET', 'Login', 'index', []);
    $respOpenIndex = $loginCtrl->index();
    assertSecCode(!($respOpenIndex instanceof Response && $respOpenIndex->getCode() === 404), '未启用安全码时 Login::index 应正常放行');

    bindSecRequest($app, 'GET', 'Checkcode', 'index', ['type' => 'verify']);
    $baseLevel = ob_get_level();
    ob_start();
    ob_start();
    $checkcodeCtrl->index();
    $pngOpen = (string) ob_get_contents();
    while (ob_get_level() > $baseLevel) {
        ob_end_clean();
    }
    assertSecCode(strncmp($pngOpen, "\x89PNG\r\n\x1a\n", 8) === 0, '未启用安全码时 Checkcode::index 应正常输出验证码');
    $openCode = (string) Session::get($verifySessionKey);

    bindSecRequest($app, 'POST', 'Login', 'doLogin', [], [
        'form' => [
            'username' => base64_encode(urlencode('admin')),
            'password' => base64_encode(urlencode('SecretPass!123')),
            'code'     => $openCode,
        ],
    ]);
    $respOpenLogin = $loginCtrl->doLogin();
    assertSecCode(($respOpenLogin->getData()['status'] ?? false) === true, '未启用安全码时 Login::doLogin 应正常登录');

    echo "admin_panel_security_code_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_array($originalAdminConfig)) {
        Config::set($originalAdminConfig, 'admin');
    }
    removeSecDir($tmpCacheDir);
}

exit($exitCode);
