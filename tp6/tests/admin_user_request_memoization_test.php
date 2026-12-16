<?php

use app\admin\middleware\AdminAuth;
use app\admin\model\AdminUserModel;
use app\admin\model\OperationlogModel;
use app\admin\service\AdminManagerService;
use app\admin\service\AdminUserService;
use app\admin\service\RbacService;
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
    /**
     * 将 PHP 警告与提示转换为异常
     *
     * @param int    $severity 错误级别
     * @param string $message  错误信息
     * @param string $file     错误文件
     * @param int    $line     错误行号
     * @return bool
     */
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件
 * @param string $message   失败提示
 * @return void
 */
function assertMemoTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 断言两值严格相等
 *
 * @param mixed  $expected 预期值
 * @param mixed  $actual   实际值
 * @param string $message  失败提示
 * @return void
 */
function assertMemoSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 构造并绑定模拟 HTTP 请求到容器
 *
 * @param App   $app     应用实例
 * @param array $options 请求选项
 * @return Request
 */
function bindMemoRequest(App $app, array $options = []): Request
{
    $method = strtoupper($options['method'] ?? 'GET');
    $baseUrl = $options['base_url'] ?? '/admin/Role/index';
    $server = [
        'REQUEST_METHOD' => $method,
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
        'REQUEST_URI'    => $baseUrl,
    ];
    if (!empty($options['ajax'])) {
        $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }

    $request = new Request();
    $request->withServer($server);
    $request->setMethod($method);
    $request->setController($options['controller'] ?? 'Role');
    $request->setAction($options['action'] ?? 'index');
    $request->setBaseUrl($baseUrl);
    $request->setUrl($options['url'] ?? $baseUrl);
    if (isset($options['post'])) {
        $request->withPost($options['post']);
    }
    $request->noNeedLogin = $options['noNeedLogin'] ?? [];
    $request->noNeedPermission = $options['noNeedPermission'] ?? [];
    $app->instance('request', $request);

    return $request;
}

/**
 * 递归删除临时测试目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function cleanupMemoDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (is_array($items)) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                cleanupMemoDir($path);
            } else {
                @unlink($path);
            }
        }
    }
    @rmdir($dir);
}

/**
 * 初始化 SQLite 内存测试表
 *
 * @return void
 */
function createMemoTestTables(): void
{
    Db::execute('CREATE TABLE IF NOT EXISTS user (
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

    Db::execute('CREATE TABLE IF NOT EXISTS role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::execute('CREATE TABLE IF NOT EXISTS access (
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(64) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1
    )');

    Db::execute('CREATE TABLE IF NOT EXISTS login_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        logintime INTEGER NOT NULL DEFAULT 0,
        loginip VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 0,
        password VARCHAR(64) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT ""
    )');

    Db::execute('CREATE TABLE IF NOT EXISTS operation_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid INTEGER NOT NULL DEFAULT 0,
        time INTEGER NOT NULL DEFAULT 0,
        ip VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 0,
        method VARCHAR(32) NOT NULL DEFAULT "",
        url VARCHAR(512) NOT NULL DEFAULT "",
        params TEXT NOT NULL DEFAULT "",
        response TEXT NOT NULL DEFAULT ""
    )');
}

/**
 * 写入测试基础数据
 *
 * @return void
 */
function seedMemoTestData(): void
{
    createMemoTestTables();
    Db::execute('DELETE FROM user');
    Db::execute('DELETE FROM role');
    Db::execute('DELETE FROM access');
    Db::execute('DELETE FROM login_log');
    Db::execute('DELETE FROM operation_log');

    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '普通运营', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '只读观察员', 'parentid' => 2, 'status' => 1],
    ]);

    Db::name('access')->insertAll([
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'role', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'role', 'action' => 'roleadd', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'role', 'action' => 'roleedit', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'role', 'action' => 'roledetail', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'role', 'action' => 'authorize', 'status' => 1],
    ]);

    $verify = 'ab12cd';
    Db::name('user')->insertAll([
        [
            'id'       => 1,
            'username' => 'super_admin',
            'nickname' => '超管',
            'password' => PasswordHelper::hashPassword('AdminPass123!', $verify),
            'verify'   => $verify,
            'email'    => 'super@example.com',
            'role_id'  => 1,
            'status'   => AdminUserModel::STATUS_ENABLE,
            'remark'   => 'root',
        ],
        [
            'id'       => 2,
            'username' => 'operator',
            'nickname' => '运营A',
            'password' => PasswordHelper::hashPassword('OperPass123!', $verify),
            'verify'   => $verify,
            'email'    => 'operator@example.com',
            'role_id'  => 2,
            'status'   => AdminUserModel::STATUS_ENABLE,
            'remark'   => 'op',
        ],
        [
            'id'       => 3,
            'username' => 'viewer',
            'nickname' => '观察员',
            'password' => PasswordHelper::hashPassword('ViewPass123!', $verify),
            'verify'   => $verify,
            'email'    => 'viewer@example.com',
            'role_id'  => 3,
            'status'   => AdminUserModel::STATUS_ENABLE,
            'remark'   => 'view',
        ],
    ]);
}

$app = new class (dirname(__DIR__)) extends App {
    /** @var bool 是否模拟 CLI 运行态 */
    public bool $simulateConsole = false;

    /**
     * 控制测试运行态（HTTP / CLI）
     *
     * @return bool
     */
    public function runningInConsole(): bool
    {
        return $this->simulateConsole;
    }
};
$app->initialize();

$cachePath = sys_get_temp_dir() . '/ztbcms_admin_user_memo_' . uniqid('', true);
configureIsolatedTestFileCache($cachePath);

$exitCode = 0;

try {
    Config::set([
        'default'     => 'admin_user_memo_test',
        'connections' => [
            'admin_user_memo_test' => [
                'type'        => 'sqlite',
                'database'    => ':memory:',
                'prefix'      => '',
                'trigger_sql' => true,
            ],
        ],
    ], 'database');

    seedMemoTestData();

    $userSelectCount = 0;
    Db::listen(static function (string $sql) use (&$userSelectCount): void {
        $trimmed = ltrim($sql);
        if (stripos($trimmed, 'SELECT ') === 0 && preg_match('/\bFROM\s+[`"\[]?user[`"\]]?\b/i', $trimmed) === 1) {
            $userSelectCount++;
        }
    });

    $service = AdminUserService::getInstance();
    $managerService = new AdminManagerService();
    $rbacService = new RbacService();
    $auth = new AdminAuth();

    // ==================== 1. 登录并模拟单次 HTTP 页面请求（AdminAuth + 6 次 hasPermission + getInfo + getRealtimeOperatorRoleId + getAdminUserInfoById + OperationlogModel::record） ====================
    bindMemoRequest($app, ['method' => 'POST', 'controller' => 'Login', 'action' => 'doLogin', 'base_url' => '/admin/Login/doLogin']);
    assertMemoSame(true, $service->login('operator', 'OperPass123!'), '普通运营登录应成功');

    // 预热 RBAC 权限缓存，聚焦统计 user 表查询次数
    $rbacService->getRoleAccessList(2);

    // 模拟一次完整后台页面 + 写审计链路请求
    $req1 = bindMemoRequest($app, [
        'method'     => 'POST',
        'controller' => 'Role',
        'action'     => 'index',
        'base_url'   => '/admin/Role/index',
        'post'       => ['foo' => 'bar'],
        'ajax'       => true,
    ]);
    $userSelectCount = 0;

    $passed = false;
    $resp = $auth->handle($req1, function () use (&$passed, $service, $rbacService): Response {
        $passed = true;
        // 模拟视图模板 6 次 hasPermission 按钮权限检查
        assertMemoSame(true, $service->hasPermission('admin', 'Role', 'index'), '应拥有 Role/index 权限');
        assertMemoSame(true, $service->hasPermission('admin', 'Role', 'roleAdd'), '应拥有 Role/roleAdd 权限');
        assertMemoSame(true, $service->hasPermission('admin', 'Role', 'roleEdit'), '应拥有 Role/roleEdit 权限');
        assertMemoSame(true, $service->hasPermission('admin', 'Role', 'roleDetail'), '应拥有 Role/roleDetail 权限');
        assertMemoSame(true, $service->hasPermission('admin', 'Role', 'authorize'), '应拥有 Role/authorize 权限');
        assertMemoSame(false, $service->hasPermission('admin', 'Role', 'roleDelete'), '不应拥有 Role/roleDelete 权限');

        // 模拟控制器与服务层多次读取当前操作者信息
        $info = $service->getInfo();
        assertMemoSame(2, (int) ($info['id'] ?? 0), 'getInfo 应返回用户 2');
        assertMemoSame(2, $service->getRealtimeOperatorRoleId(), 'getRealtimeOperatorRoleId 应返回角色 2');
        $operator = $service->getRealtimeOperatorInfo();
        assertMemoTrue(is_array($operator) && !array_key_exists('password', $operator) && !array_key_exists('verify', $operator), '操作者资料不应暴露 password/verify');

        // 模拟通过 getAdminUserInfoById 与 RbacService::enableUserAccess 读取同一用户
        $byId = $service->getAdminUserInfoById('2');
        assertMemoSame(true, $byId['status'] ?? false, 'getAdminUserInfoById 应命中同请求快照');
        assertMemoTrue(!array_key_exists('password', $byId['data']) && !array_key_exists('verify', $byId['data']), 'getAdminUserInfoById 不应返回 password/verify');
        assertMemoSame(true, $rbacService->enableUserAccess(2, 'admin', 'Role', 'index')['status'] ?? false, 'enableUserAccess 应复用同请求快照');

        return Response::create(json_encode(['status' => true, 'code' => 200, 'data' => null, 'msg' => 'ok']), 'html');
    });

    assertMemoSame(true, $passed, 'AdminAuth 应放行已授权运营账号');
    // 模拟请求结束阶段审计日志记录
    assertMemoSame(true, OperationlogModel::record($resp), 'OperationlogModel::record 应成功落库');
    assertMemoSame(1, $userSelectCount, '单次 HTTP 请求内（AdminAuth + 6 次 hasPermission + 控制器/服务 + OperationlogModel::record）对 user 表应仅执行 1 次 SELECT');

    // 验证同请求内查询不存在用户 ID 的负缓存（连续查两次仅 1 次 SELECT）
    $userSelectCount = 0;
    $missing1 = $service->getAdminUserInfoById(9999);
    $missing2 = $service->getAdminUserInfoById(9999);
    assertMemoSame(false, $missing1['status'] ?? true, '不存在用户首次查询应失败');
    assertMemoSame(false, $missing2['status'] ?? true, '不存在用户二次查询应失败');
    assertMemoSame(1, $userSelectCount, '同一请求内不存在用户 ID 应命中负缓存，仅查库 1 次');

    // 验证查询其他用户 ID 不得污染当前登录用户 Session
    $other = $service->getAdminUserInfoById(3);
    assertMemoSame(3, (int) ($other['data']['id'] ?? 0), '应能查询到用户 3');
    assertMemoSame(2, (int) (Session::get(AdminUserService::KEY_USER_INFO)['id'] ?? 0), 'getAdminUserInfoById 查询其他用户不得覆盖当前登录会话');

    // ==================== 2. 跨 HTTP 请求自动隔离：外部禁用/变更角色后下一次请求立即生效 ====================
    Db::name('user')->where('id', 2)->update(['status' => AdminUserModel::STATUS_DISABLE]);

    $req2 = bindMemoRequest($app, [
        'method'     => 'GET',
        'controller' => 'Role',
        'action'     => 'index',
        'base_url'   => '/admin/Role/index',
        'ajax'       => true,
    ]);
    $userSelectCount = 0;
    $req2Passed = false;
    $req2Resp = $auth->handle($req2, function () use (&$req2Passed): Response {
        $req2Passed = true;
        return Response::create('ok', 'html');
    });
    assertMemoSame(false, $req2Passed, '外部禁用账号后，新 HTTP 请求必须立即被 AdminAuth 拒绝');
    assertMemoSame(1, $userSelectCount, '新 HTTP 请求必须重新查库 1 次');
    $req2Body = json_decode($req2Resp->getContent(), true);
    assertMemoSame(403, (int) ($req2Body['code'] ?? 0), '被禁用账号 AJAX 请求应返回 403');
    assertMemoSame(0, $service->isLogin(), '被禁用账号会话应被清理');

    // ==================== 3. 同请求内写操作主动失效快照 ====================
    bindMemoRequest($app, ['method' => 'POST', 'controller' => 'Login', 'action' => 'doLogin', 'base_url' => '/admin/Login/doLogin']);
    assertMemoSame(true, $service->login('super_admin', 'AdminPass123!'), '超管登录应成功');

    bindMemoRequest($app, ['method' => 'POST', 'controller' => 'AdminManager', 'action' => 'myBasicsInfo', 'base_url' => '/admin/AdminManager/myBasicsInfo']);
    $beforeUpdate = $service->getInfo();
    assertMemoSame('超管', $beforeUpdate['nickname'] ?? '', '修改前应读到旧昵称');

    // 3.1 updateBasicInfo 失效本人快照
    $updRes = $managerService->updateBasicInfo(1, ['nickname' => '新超管昵称', 'email' => 'super@example.com', 'remark' => 'updated']);
    assertMemoSame(true, $updRes['status'] ?? false, 'updateBasicInfo 应成功');
    $afterUpdate = $service->getInfo();
    assertMemoSame('新超管昵称', $afterUpdate['nickname'] ?? '', '同请求内 updateBasicInfo 后应立即读到新昵称');

    // 3.2 addOrEditAdminManager 编辑其他管理员后失效其快照
    $beforeViewer = $service->getAdminUserInfoById(3);
    assertMemoSame('观察员', $beforeViewer['data']['nickname'] ?? '', '编辑前应读到旧观察员昵称');
    $editRes = $managerService->addOrEditAdminManager([
        'id'       => 3,
        'username' => 'viewer',
        'nickname' => '新观察员',
        'email'    => 'viewer@example.com',
        'role_id'  => 3,
        'status'   => 1,
    ]);
    assertMemoSame(true, $editRes['status'] ?? false, '编辑管理员应成功');
    $afterViewer = $service->getAdminUserInfoById(3);
    assertMemoSame('新观察员', $afterViewer['data']['nickname'] ?? '', '同请求内编辑管理员后应立即读到新资料');

    // 3.3 新增管理员后应清除可能存在的负缓存（预期自增 ID=4）
    assertMemoSame(false, $service->getAdminUserInfoById(4)['status'] ?? true, '新增前 ID=4 应不存在并写入负缓存');
    $addRes = $managerService->addOrEditAdminManager([
        'username' => 'new_user',
        'nickname' => '新成员',
        'password' => 'NewPass123!',
        'email'    => 'new_user@example.com',
        'role_id'  => 3,
        'status'   => 1,
    ]);
    assertMemoSame(true, $addRes['status'] ?? false, '新增管理员应成功');
    $newUser = $service->getAdminUserInfoById(4);
    assertMemoSame(true, $newUser['status'] ?? false, '同请求内新增管理员后应清除负缓存并读到新用户');

    // 3.4 删除管理员后同请求内应立即失效快照
    $delRes = $managerService->deleteAdminManager(4);
    assertMemoSame(true, $delRes['status'] ?? false, '删除管理员应成功');
    assertMemoSame(false, $service->getAdminUserInfoById(4)['status'] ?? true, '同请求内删除管理员后应立即返回不存在');

    // ==================== 4. CLI 运行态不启用请求级快照 ====================
    $app->simulateConsole = true;
    $userSelectCount = 0;
    assertMemoSame('新超管昵称', $service->getRealtimeUserInfoById(1)['nickname'] ?? '', 'CLI 首次读取应正常');
    Db::name('user')->where('id', 1)->update(['nickname' => 'CLI直改昵称']);
    assertMemoSame('CLI直改昵称', $service->getRealtimeUserInfoById(1)['nickname'] ?? '', 'CLI 模式下不应复用请求快照，应立即可见数据库变更');
    assertMemoSame(2, $userSelectCount, 'CLI 模式下两次读取应执行 2 次 SELECT');
    $app->simulateConsole = false;

    // ==================== 5. 数据库异常时保持 fail-closed 且不缓存失败结果 ====================
    bindMemoRequest($app, ['method' => 'GET', 'controller' => 'Role', 'action' => 'index', 'base_url' => '/admin/Role/index']);
    Db::execute('DROP TABLE user');
    $dbExceptionThrown = false;
    try {
        $service->getRealtimeUserInfoById(1);
    } catch (\Throwable $e) {
        $dbExceptionThrown = true;
    }
    assertMemoSame(true, $dbExceptionThrown, '数据库表缺失时 getRealtimeUserInfoById 必须 fail-closed 抛出异常');

    // 恢复表结构，同请求内重查不应命中任何错误缓存
    seedMemoTestData();
    $recovered = $service->getRealtimeUserInfoById(1);
    assertMemoSame('super_admin', $recovered['username'] ?? '', '异常未写入缓存，表恢复后同请求重查应成功返回用户数据');

    echo "admin_user_request_memoization_test passed\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
    try {
        Cache::store()->clear();
    } catch (\Throwable $e) {
    }
    cleanupMemoDir($cachePath);
}

exit($exitCode);
