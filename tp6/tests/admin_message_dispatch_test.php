<?php

use app\admin\controller\AdminMessage;
use app\admin\service\AdminUserService;
use app\admin\middleware\AdminAuth;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();
$app->http->name('admin');

error_reporting(E_ALL);

set_error_handler(
    /**
     * 将 PHP 警告与提示转换为异常
     *
     * @param int $severity 错误级别
     * @param string $message 错误信息
     * @param string $file 错误文件
     * @param int $line 错误行号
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
 * @param bool $condition 条件结果
 * @param string $message 失败提示
 * @return void
 */
function assertAdminMessageDispatch(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 重置测试管理员登录态信息
 *
 * @param array $userInfo 管理员信息
 * @return void
 */
function setTestAdminMessageUserInfo(array $userInfo): void
{
    $service = AdminUserService::getInstance();
    $ref = new ReflectionObject($service);
    if ($ref->hasProperty('userInfo')) {
        $prop = $ref->getProperty('userInfo');
        $prop->setAccessible(true);
        if ($prop->isStatic()) {
            $prop->setValue(null, null);
        } else {
            $prop->setValue($service, null);
        }
    }
    Session::set(AdminUserService::KEY_USER_ID, $userInfo['id'] ?? null);
    Session::set(AdminUserService::KEY_USER_INFO, $userInfo ?: null);
}

/**
 * 重建测试消息数据
 *
 * @return void
 */
function seedAdminMessageRows(): void
{
    Db::execute('DELETE FROM admin_message');
    Db::name('admin_message')->insertAll([
        [
            'id' => 1,
            'title' => '系统通知1',
            'content' => '系统消息内容1',
            'target' => '1',
            'target_type' => 'test',
            'sender' => '1',
            'sender_type' => 'admin',
            'receiver' => '10',
            'receiver_type' => 'admin',
            'type' => 'system',
            'read_time' => 0,
            'create_time' => 1700000001,
            'read_status' => 0,
        ],
        [
            'id' => 2,
            'title' => '业务通知2',
            'content' => '普通消息内容2',
            'target' => '2',
            'target_type' => 'test',
            'sender' => '1',
            'sender_type' => 'admin',
            'receiver' => '10',
            'receiver_type' => 'admin',
            'type' => 'notice',
            'read_time' => 0,
            'create_time' => 1700000002,
            'read_status' => 0,
        ],
        [
            'id' => 3,
            'title' => '系统通知3',
            'content' => '系统消息内容3',
            'target' => '3',
            'target_type' => 'test',
            'sender' => '1',
            'sender_type' => 'admin',
            'receiver' => '10',
            'receiver_type' => 'admin',
            'type' => 'system',
            'read_time' => 0,
            'create_time' => 1700000003,
            'read_status' => 0,
        ],
        [
            'id' => 4,
            'title' => '他人未读消息',
            'content' => '其他管理员消息',
            'target' => '4',
            'target_type' => 'test',
            'sender' => '1',
            'sender_type' => 'admin',
            'receiver' => '99',
            'receiver_type' => 'admin',
            'type' => 'system',
            'read_time' => 0,
            'create_time' => 1700000004,
            'read_status' => 0,
        ],
    ]);
}

$cacheDir = sys_get_temp_dir() . '/ztbcms_admin_msg_dispatch_cache_' . getmypid() . '_' . uniqid('', true) . '/';

try {
    // 1. 检查结构与源码去重
    $controllerRef = new ReflectionClass(AdminMessage::class);
    assertAdminMessageDispatch(
        $controllerRef->hasMethod('handleMessagePage'),
        'AdminMessage 应抽取私有方法 handleMessagePage'
    );
    $helperMethod = $controllerRef->getMethod('handleMessagePage');
    assertAdminMessageDispatch(
        $helperMethod->isPrivate(),
        'handleMessagePage 必须为 private 方法'
    );
    // 2. 配置临时缓存与内存 SQLite 数据库
    configureIsolatedTestFileCache($cacheDir);

    Config::set([
        'default' => 'admin_message_dispatch_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'admin_message_dispatch_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE admin_message (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title VARCHAR(255) NOT NULL DEFAULT "",
        content VARCHAR(255) NOT NULL DEFAULT "",
        target VARCHAR(255) NOT NULL DEFAULT "",
        target_type VARCHAR(255) NOT NULL DEFAULT "",
        sender VARCHAR(255) NOT NULL DEFAULT "",
        sender_type VARCHAR(255) NOT NULL DEFAULT "",
        receiver VARCHAR(255) NOT NULL DEFAULT "",
        receiver_type VARCHAR(255) NOT NULL DEFAULT "",
        type VARCHAR(255) NOT NULL DEFAULT "",
        read_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        read_status INTEGER NOT NULL DEFAULT 0
    )');

    Db::execute('CREATE TABLE role (id INTEGER PRIMARY KEY, status INTEGER NOT NULL DEFAULT 1)');
    Db::execute('CREATE TABLE access (role_id INTEGER, app TEXT, controller TEXT, action TEXT)');
    Db::execute('CREATE TABLE user (id INTEGER PRIMARY KEY, role_id INTEGER, status INTEGER)');
    Db::name('user')->insert(['id' => 10, 'role_id' => 2, 'status' => 1]);

    setTestAdminMessageUserInfo([
        'id' => 10,
        'username' => 'msg_tester',
        'role_id' => 2,
    ]);

    /** @var AdminMessage $controller */
    $controller = $controllerRef->newInstanceWithoutConstructor();

    Config::set(array_merge(Config::get('view'), [
        'view_path' => dirname(__DIR__) . '/app/admin/view/',
        'layout_on' => false,
        'cache_path' => $cacheDir,
    ]), 'view');

    $pages = [
        'index' => ['所有通知', []],
        'noRead' => ['未读通知', ['read_status' => 0]],
        'system' => ['系统通知', ['type' => 'system']],
    ];
    $dispatch = function (Request $request, string $entry) use ($app, $controller) {
        $request->setController('AdminMessage')->setAction($entry)->setBaseUrl('/admin/AdminMessage/' . $entry);
        $request->noNeedLogin = $controller->noNeedLogin;
        $request->noNeedPermission = $controller->noNeedPermission;
        $app->instance('request', $request);
        return (new AdminAuth())->handle($request, function () use ($controller, $entry) {
            return $controller->{$entry}();
        });
    };

    // 3. 逐一验证 index / noRead / system 三个入口仅渲染 GET 页面，不再通过 _action 分发写操作，且前端复用独立接口
    $roleId = 2;
    foreach ($pages as $entryMethod => [$title, $filters]) {
        Db::name('role')->insert(['id' => $roleId]);
        Db::name('access')->insert([
            'role_id' => $roleId, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => $entryMethod,
        ]);
        Db::name('user')->where('id', 10)->update(['role_id' => $roleId]);
        $roleId++;
        $request = (new Request())->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost']);
        $html = $dispatch($request, $entryMethod);
        assertAdminMessageDispatch(strpos($html, "<h3>{$title}</h3>") !== false, "{$entryMethod} 页面标题错误");
        assertAdminMessageDispatch(
            (strpos($html, '<pre>') !== false) === ($entryMethod === 'system'),
            '仅系统通知页面应展示类型说明'
        );
        preg_match('/var messageListUrl = (.+?);/', $html, $listUrlMatch);
        preg_match('/var readMsgUrl = (.+?);/', $html, $readUrlMatch);
        preg_match('/var readMsgAllUrl = (.+?);/', $html, $readAllUrlMatch);
        assertAdminMessageDispatch(
            json_decode($listUrlMatch[1] ?? '', true) === api_url('/admin/AdminMessage/getAdminMsgList'),
            "{$entryMethod} 页面应复用 getAdminMsgList 独立接口"
        );
        assertAdminMessageDispatch(
            json_decode($readUrlMatch[1] ?? '', true) === api_url('/admin/AdminMessage/readMsg'),
            "{$entryMethod} 页面应复用 readMsg 独立接口"
        );
        assertAdminMessageDispatch(
            json_decode($readAllUrlMatch[1] ?? '', true) === api_url('/admin/AdminMessage/readMsgAll'),
            "{$entryMethod} 页面应复用 readMsgAll 独立接口"
        );
        preg_match('/where: (\{[^}]*\})/', $html, $queryMatch);
        $query = json_decode($queryMatch[1] ?? '', true);
        assertAdminMessageDispatch(
            $query === array_merge(['page' => 1, 'limit' => 20], $filters),
            "{$entryMethod} 初始分页或筛选条件错误"
        );
        seedAdminMessageRows();

        // 3.0 页面入口拒绝 POST 且忽略旧 _action 写分发
        $reqLegacyPost = new Request();
        $reqLegacyPost->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'])->withPost([
            '_action' => 'readMsg',
            'ids' => [1],
        ]);
        $legacyPostResp = $dispatch($reqLegacyPost, $entryMethod);
        assertAdminMessageDispatch(
            $legacyPostResp->getCode() === 405,
            "{$entryMethod} 不再接受 POST 请求，应返回 405"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 1)->value('read_status') === 0,
            "{$entryMethod} POST _action=readMsg 不应修改消息状态"
        );

        // 3.1 独立只读接口 GET getAdminMsgList
        $reqList = new Request();
        $reqList->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost'])->withGet([
            'page' => 1,
            'limit' => 15,
        ]);
        $listRes = $dispatch($reqList, 'getAdminMsgList')->getData();
        assertAdminMessageDispatch(
            ($listRes['status'] ?? false) === true && ($listRes['code'] ?? 0) === 200,
            "{$entryMethod} 场景下 getAdminMsgList 应返回成功"
        );
        assertAdminMessageDispatch(
            ($listRes['data']['total_items'] ?? -1) === 3,
            "{$entryMethod} 场景下仅应返回当前管理员(10)的 3 条消息，实际：" . ($listRes['data']['total_items'] ?? 'null')
        );

        Db::name('admin_message')->where('id', 3)->update(['read_status' => 1]);
        $reqPage = new Request();
        $reqPage->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost'])
            ->withGet(array_merge($query, ['page' => 2, 'limit' => 1]));
        $page = $dispatch($reqPage, 'getAdminMsgList')->getData()['data'];
        assertAdminMessageDispatch(
            (int) $page['total_items'] === ($entryMethod === 'index' ? 3 : 2)
            && array_map('intval', $page['items']->column('id')) === [$entryMethod === 'index' ? 2 : 1],
            "{$entryMethod} 场景下 getAdminMsgList 应按页面筛选条件返回第二页"
        );
        Db::name('admin_message')->where('id', 3)->update(['read_status' => 0]);

        // 3.2 独立接口 POST readMsg（携带他人消息 ID=4，验证越权消息不会被置为已读）
        $reqRead = new Request();
        $reqRead->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'])->withPost([
            'ids' => [1, 4],
        ]);
        $readRes = $dispatch($reqRead, 'readMsg')->getData();
        assertAdminMessageDispatch(
            ($readRes['status'] ?? false) === true,
            "{$entryMethod} 场景下 POST readMsg 应返回成功"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 1)->value('read_status') === 1,
            "{$entryMethod} 场景下 readMsg 应将 id=1 标记为已读"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 2)->value('read_status') === 0,
            "{$entryMethod} 场景下 readMsg 不应修改未指定的 id=2"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 4)->value('read_status') === 0,
            "{$entryMethod} 场景下 readMsg 不应修改他人消息 id=4"
        );

        // 3.3 独立接口 POST readMsgAll（先按 type=system 全部已读，再全量已读）
        $reqReadAllSystem = new Request();
        $reqReadAllSystem->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'])->withPost([
            'type' => 'system',
        ]);
        $readAllSystemRes = $dispatch($reqReadAllSystem, 'readMsgAll')->getData();
        assertAdminMessageDispatch(
            ($readAllSystemRes['status'] ?? false) === true,
            "{$entryMethod} 场景下 POST readMsgAll(type=system) 应返回成功"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 3)->value('read_status') === 1,
            "{$entryMethod} 场景下 readMsgAll(type=system) 应将 id=3 标记为已读"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 2)->value('read_status') === 0,
            "{$entryMethod} 场景下 readMsgAll(type=system) 不应标记非 system 类型消息 id=2"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 4)->value('read_status') === 0,
            "{$entryMethod} 场景下 readMsgAll(type=system) 不应标记他人消息 id=4"
        );

        $reqReadAll = new Request();
        $reqReadAll->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'])->withPost([]);
        $readAllRes = $dispatch($reqReadAll, 'readMsgAll')->getData();
        assertAdminMessageDispatch(
            ($readAllRes['status'] ?? false) === true,
            "{$entryMethod} 场景下 POST readMsgAll(全部) 应返回成功"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 2)->value('read_status') === 1,
            "{$entryMethod} 场景下 readMsgAll(全部) 应将 id=2 标记为已读"
        );
        assertAdminMessageDispatch(
            (int) Db::name('admin_message')->where('id', 4)->value('read_status') === 0,
            "{$entryMethod} 场景下 readMsgAll(全部) 不应标记他人消息 id=4"
        );
    }
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    restore_error_handler();
    exit(1);
} finally {
    setTestAdminMessageUserInfo([]);
    Session::delete(AdminUserService::KEY_USER_ID);
    Session::delete(AdminUserService::KEY_USER_INFO);
    restore_error_handler();
    if (is_dir($cacheDir)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($cacheDir);
    }
}

echo "admin_message_dispatch_test passed\n";
