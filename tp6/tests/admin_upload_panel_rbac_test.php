<?php

declare(strict_types=1);

use app\admin\controller\upload\Panel;
use app\admin\middleware\AdminAuth;
use app\admin\service\AdminUserService;
use app\common\libs\helper\PaginationHelper;
use app\common\model\upload\AttachmentGroupModel;
use app\common\model\upload\AttachmentModel;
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
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertPanelTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertPanelSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                '断言失败: %s | 预期: %s | 实际: %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

function cleanupPanelTempDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            cleanupPanelTempDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function resetPanelAdminState(): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
    Session::clear();
}

function dispatchPanelAction(
    App $app,
    string $action,
    int $loginUserId,
    string $httpMethod = 'POST',
    array $get = [],
    array $post = [],
    array $extraServer = [],
    array $headers = []
) {
    resetPanelAdminState();
    Session::set(AdminUserService::KEY_USER_ID, $loginUserId);

    $server = array_merge([
        'REQUEST_METHOD'        => strtoupper($httpMethod),
        'REMOTE_ADDR'           => '127.0.0.1',
        'HTTP_HOST'             => 'localhost',
        'REQUEST_URI'           => '/admin/upload.Panel/' . $action,
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ], $extraServer);

    $request = new Request();
    $request->withServer($server)
        ->withGet($get)
        ->withPost($post);
    if (!empty($headers)) {
        $request->withHeader($headers);
    }
    $request->setController('upload.Panel');
    $request->setAction($action);

    $panelRef = new ReflectionClass(Panel::class);
    $defaultProps = $panelRef->getDefaultProperties();
    $request->noNeedLogin = $defaultProps['noNeedLogin'] ?? [];
    $request->noNeedPermission = $defaultProps['noNeedPermission'] ?? [];
    $app->instance('request', $request);

    /** @var Panel $controller */
    $controller = $panelRef->newInstanceWithoutConstructor();

    return (new AdminAuth())->handle($request, function (Request $req) use ($controller, $action) {
        $res = $controller->{$action}($req);
        if ($res instanceof Response) {
            return $res;
        }
        return json($res);
    });
}

$tmpDir = sys_get_temp_dir() . '/ztbcms_upload_panel_rbac_' . uniqid('', true) . DIRECTORY_SEPARATOR;
@mkdir($tmpDir . 'cache', 0777, true);
@mkdir($tmpDir . 'temp', 0777, true);

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tmpDir);
    $app->initialize();
    $app->http->name('admin');
    $app->setAppPath(dirname(__DIR__) . '/app/admin/');
    configureIsolatedTestFileCache($tmpDir . 'cache');

    Config::set([
        'default'         => 'sqlite',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'sqlite' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Config::set(array_merge(Config::get('view'), [
        'view_path'  => dirname(__DIR__) . '/app/admin/view/',
        'layout_on'  => false,
        'cache_path' => $tmpDir . 'temp' . DIRECTORY_SEPARATOR,
    ]), 'view');

    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1
    )');

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(128) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 2,
        status INTEGER NOT NULL DEFAULT 1
    )');

    Db::execute('CREATE TABLE access (
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL,
        controller VARCHAR(128) NOT NULL,
        action VARCHAR(64) NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
    )');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT
    )');

    Db::execute('CREATE TABLE attachment_group (
        group_id INTEGER PRIMARY KEY AUTOINCREMENT,
        pid INTEGER NOT NULL DEFAULT 0,
        group_type VARCHAR(64) NOT NULL DEFAULT "",
        group_name VARCHAR(255) NOT NULL DEFAULT "",
        sort INTEGER NOT NULL DEFAULT 0,
        delete_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::execute('CREATE TABLE attachment (
        aid INTEGER PRIMARY KEY AUTOINCREMENT,
        module VARCHAR(32) NOT NULL DEFAULT "image",
        filename VARCHAR(255) NOT NULL DEFAULT "",
        filepath VARCHAR(512) NOT NULL DEFAULT "",
        fileurl VARCHAR(1024) NOT NULL DEFAULT "",
        filethumb VARCHAR(1024) NOT NULL DEFAULT "",
        filesize INTEGER NOT NULL DEFAULT 0,
        fileext VARCHAR(32) NOT NULL DEFAULT "jpg",
        is_private INTEGER NOT NULL DEFAULT 0,
        user_id INTEGER NOT NULL DEFAULT 0,
        user_type VARCHAR(32) NOT NULL DEFAULT "admin",
        group_id INTEGER NOT NULL DEFAULT 0,
        upload_ip VARCHAR(64) NOT NULL DEFAULT "",
        hash VARCHAR(64) NOT NULL DEFAULT "",
        driver VARCHAR(32) NOT NULL DEFAULT "Local",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0,
        delete_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '零权限只读运营', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '仅新增分组运营', 'parentid' => 1, 'status' => 1],
    ]);

    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'super', 'nickname' => 'Super', 'role_id' => 1, 'status' => 1],
        ['id' => 2, 'username' => 'readonly', 'nickname' => 'Readonly', 'role_id' => 2, 'status' => 1],
        ['id' => 3, 'username' => 'partial', 'nickname' => 'Partial', 'role_id' => 3, 'status' => 1],
    ]);

    Db::name('access')->insert([
        'role_id'    => 3,
        'app'        => 'admin',
        'controller' => 'upload.Panel',
        'action'     => 'addGalleryGroup',
        'status'     => 1,
    ]);

    Db::name('attachment_group')->insertAll([
        ['group_id' => 10, 'group_type' => 'image', 'group_name' => '轮播图', 'sort' => 10, 'delete_time' => 0],
        ['group_id' => 11, 'group_type' => 'image', 'group_name' => '商品图', 'sort' => 5, 'delete_time' => 0],
    ]);

    Db::name('attachment')->insertAll([
        ['aid' => 101, 'module' => 'image', 'filename' => 'admin1.jpg', 'filepath' => 'image/a1.jpg', 'fileurl' => '/d/file/image/a1.jpg', 'filethumb' => '/d/file/image/a1.jpg', 'user_id' => 1, 'user_type' => 'admin', 'group_id' => 10, 'delete_time' => 0],
        ['aid' => 102, 'module' => 'image', 'filename' => 'admin2.jpg', 'filepath' => 'image/a2.jpg', 'fileurl' => '/d/file/image/a2.jpg', 'filethumb' => '/d/file/image/a2.jpg', 'user_id' => 1, 'user_type' => 'admin', 'group_id' => 10, 'delete_time' => 0],
        ['aid' => 103, 'module' => 'image', 'filename' => 'admin3.jpg', 'filepath' => 'image/a3.jpg', 'fileurl' => '/d/file/image/a3.jpg', 'filethumb' => '/d/file/image/a3.jpg', 'user_id' => 1, 'user_type' => 'admin', 'group_id' => 11, 'delete_time' => 0],
        ['aid' => 201, 'module' => 'image', 'filename' => 'front_user.jpg', 'filepath' => 'image/u1.jpg', 'fileurl' => '/d/file/image/u1.jpg', 'filethumb' => '/d/file/image/u1.jpg', 'user_id' => 888, 'user_type' => 'user', 'group_id' => 10, 'delete_time' => 0],
    ]);

    Cache::clear();

    // ==================== 1. 静态配置与菜单节点核对 ====================
    $panelDefaultProps = (new ReflectionClass(Panel::class))->getDefaultProperties();
    assertPanelSame(
        ['index', 'getFilesByGroupIdList', 'getGalleryGroup'],
        $panelDefaultProps['noNeedPermission'] ?? [],
        'Panel::$noNeedPermission 必须仅包含 3 个只读接口，绝不能包含 * 或写操作'
    );

    $menuTree = require dirname(__DIR__) . '/app/admin/install/Menu.php';
    $menuRoutes = [];
    $collectRoutes = function (array $items) use (&$collectRoutes, &$menuRoutes): void {
        foreach ($items as $item) {
            if (!empty($item['route'])) {
                $menuRoutes[] = $item['route'];
            }
            if (!empty($item['child']) && is_array($item['child'])) {
                $collectRoutes($item['child']);
            }
        }
    };
    $collectRoutes($menuTree);
    foreach (['deleteFiles', 'moveGalleryGroup', 'addGalleryGroup', 'editGalleryGroup', 'delGalleryGroup'] as $writeAct) {
        assertPanelTrue(
            in_array('admin/upload.panel/' . $writeAct, $menuRoutes, true),
            "admin/install/Menu.php 必须包含权限节点 admin/upload.panel/{$writeAct}"
        );
    }

    // ==================== 2. RBAC 权限隔离：只读角色读放行、写全部 403 ====================
    // 只读角色访问 getFilesByGroupIdList / getGalleryGroup 放行
    $roListRes = dispatchPanelAction($app, 'getFilesByGroupIdList', 2, 'GET', ['module' => 'image', 'group_id' => 'all', 'limit' => 10]);
    assertPanelSame(true, $roListRes->getData()['status'] ?? false, '只读角色应允许访问 getFilesByGroupIdList');

    $roGroupRes = dispatchPanelAction($app, 'getGalleryGroup', 2, 'GET', ['group_type' => 'image']);
    assertPanelSame(true, $roGroupRes->getData()['status'] ?? false, '只读角色应允许访问 getGalleryGroup');

    // 只读角色访问全部 5 个写接口必须 403 拦截
    $writePayloads = [
        'deleteFiles'      => ['files' => [['aid' => 101]]],
        'moveGalleryGroup' => ['files' => [['aid' => 101]], 'group_id' => 11],
        'addGalleryGroup'  => ['group_name' => '越权分组', 'group_type' => 'image'],
        'editGalleryGroup' => ['group_id' => 10, 'group_name' => '越权改名'],
        'delGalleryGroup'  => ['group_id' => 10],
    ];
    foreach ($writePayloads as $writeAct => $payload) {
        $denyRes = dispatchPanelAction($app, $writeAct, 2, 'POST', [], $payload);
        assertPanelSame(403, (int) ($denyRes->getData()['code'] ?? 0), "零权限管理员调用 {$writeAct} 必须返回 403");
    }
    // 确认数据完好无损
    assertPanelSame(0, (int) Db::name('attachment')->where('aid', 101)->value('delete_time'), '被拦截后附件 101 不应被删除');
    assertPanelSame('轮播图', (string) Db::name('attachment_group')->where('group_id', 10)->value('group_name'), '被拦截后分组 10 不应被篡改');

    // 仅授予 addGalleryGroup 的部分权限角色：addGalleryGroup 放行，deleteFiles 403
    $partialAddRes = dispatchPanelAction($app, 'addGalleryGroup', 3, 'POST', [], ['group_name' => '授权新增分组', 'group_type' => 'image']);
    assertPanelSame(true, $partialAddRes->getData()['status'] ?? false, '已授予 addGalleryGroup 的角色应允许新增分组');
    $partialDelRes = dispatchPanelAction($app, 'deleteFiles', 3, 'POST', [], ['files' => [['aid' => 101]]]);
    assertPanelSame(403, (int) ($partialDelRes->getData()['code'] ?? 0), '未授予 deleteFiles 的角色必须返回 403');

    // ==================== 3. 严格 POST 校验（防 GET 与 _method/X-HTTP-Method-Override 绕过） ====================
    foreach (array_keys($writePayloads) as $writeAct) {
        $getRes = dispatchPanelAction($app, $writeAct, 1, 'GET', [], $writePayloads[$writeAct]);
        assertPanelSame(405, $getRes->getCode(), "{$writeAct} 拒绝 GET 请求应返回 HTTP 405");

        $overrideRes = dispatchPanelAction(
            $app,
            $writeAct,
            1,
            'GET',
            ['_method' => 'POST'],
            array_merge($writePayloads[$writeAct], ['_method' => 'POST']),
            ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST'],
            ['X-HTTP-Method-Override' => 'POST']
        );
        assertPanelSame(405, $overrideRes->getCode(), "{$writeAct} 必须拒绝 GET + 方法覆写绕过并返回 405");
    }

    // ==================== 4. PHP 8 非法入参校验（绝不抛 TypeError/Warning） ====================
    foreach ([null, '', 'not-array', [], [['no_aid' => 1]], [['aid' => 0]], [['aid' => -5]], [['aid' => '1abc']], [['aid' => ['1']]]] as $badFiles) {
        $r1 = dispatchPanelAction($app, 'deleteFiles', 1, 'POST', [], ['files' => $badFiles]);
        assertPanelSame(false, $r1->getData()['status'] ?? true, 'deleteFiles 必须拒绝非法 files 参数');

        $r2 = dispatchPanelAction($app, 'moveGalleryGroup', 1, 'POST', [], ['files' => $badFiles, 'group_id' => 11]);
        assertPanelSame(false, $r2->getData()['status'] ?? true, 'moveGalleryGroup 必须拒绝非法 files 参数');
    }

    foreach (['', '   ', -1, 'abc', ['10'], '10.5'] as $badGroupId) {
        $rMove = dispatchPanelAction($app, 'moveGalleryGroup', 1, 'POST', [], ['files' => [['aid' => 101]], 'group_id' => $badGroupId]);
        assertPanelSame(false, $rMove->getData()['status'] ?? true, 'moveGalleryGroup 必须拒绝非法 group_id');
    }
    $rNonExistGroup = dispatchPanelAction($app, 'moveGalleryGroup', 1, 'POST', [], ['files' => [['aid' => 101]], 'group_id' => 9999]);
    assertPanelSame(false, $rNonExistGroup->getData()['status'] ?? true, 'moveGalleryGroup 必须拒绝不存在的目标分组');

    foreach (['', '   ', str_repeat('a', 101), ['arr']] as $badName) {
        $rAdd = dispatchPanelAction($app, 'addGalleryGroup', 1, 'POST', [], ['group_name' => $badName, 'group_type' => 'image']);
        assertPanelSame(false, $rAdd->getData()['status'] ?? true, 'addGalleryGroup 必须拒绝非法 group_name');

        $rEdit = dispatchPanelAction($app, 'editGalleryGroup', 1, 'POST', [], ['group_id' => 10, 'group_name' => $badName]);
        assertPanelSame(false, $rEdit->getData()['status'] ?? true, 'editGalleryGroup 必须拒绝非法 group_name');
    }

    foreach ([0, -1, '', 'abc', ['10']] as $badPosId) {
        $rDelG = dispatchPanelAction($app, 'delGalleryGroup', 1, 'POST', [], ['group_id' => $badPosId]);
        assertPanelSame(false, $rDelG->getData()['status'] ?? true, 'delGalleryGroup 必须拒绝非正整数 group_id');

        $rEditG = dispatchPanelAction($app, 'editGalleryGroup', 1, 'POST', [], ['group_id' => $badPosId, 'group_name' => '正常名称']);
        assertPanelSame(false, $rEditG->getData()['status'] ?? true, 'editGalleryGroup 必须拒绝非正整数 group_id');
    }

    // ==================== 5. user_type=admin 隔离：前台用户附件绝不可被越权移动或删除 ====================
    // 5.1 仅传入前台附件 aid=201
    $frontOnlyMove = dispatchPanelAction($app, 'moveGalleryGroup', 1, 'POST', [], ['files' => [['aid' => 201]], 'group_id' => 11]);
    assertPanelSame(false, $frontOnlyMove->getData()['status'] ?? true, 'moveGalleryGroup 不得操作纯前台用户附件');
    assertPanelSame(10, (int) Db::name('attachment')->where('aid', 201)->value('group_id'), '前台用户附件 201 分组必须保持不变');

    $frontOnlyDel = dispatchPanelAction($app, 'deleteFiles', 1, 'POST', [], ['files' => [['aid' => 201]]]);
    assertPanelSame(false, $frontOnlyDel->getData()['status'] ?? true, 'deleteFiles 不得删除纯前台用户附件');
    assertPanelSame(0, (int) Db::name('attachment')->where('aid', 201)->value('delete_time'), '前台用户附件 201 不得被软删除');

    // 5.2 混合传入后台附件(103) + 前台附件(201) 移动至未分组(0)
    $mixedMove = dispatchPanelAction($app, 'moveGalleryGroup', 1, 'POST', [], ['files' => [['aid' => 103], ['aid' => 201]], 'group_id' => 0]);
    assertPanelSame(true, $mixedMove->getData()['status'] ?? false, '包含后台附件时移动至未分组(0)应成功');
    assertPanelSame(0, (int) Db::name('attachment')->where('aid', 103)->value('group_id'), '后台附件 103 应被移至未分组 0');
    assertPanelSame(10, (int) Db::name('attachment')->where('aid', 201)->value('group_id'), '混合请求中的前台附件 201 分组不得被篡改');

    // 恢复 103 到分组 11 以供后续测试
    $restoreMove = dispatchPanelAction($app, 'moveGalleryGroup', 1, 'POST', [], ['files' => [['aid' => 103]], 'group_id' => 11]);
    assertPanelSame(true, $restoreMove->getData()['status'] ?? false, '后台附件 103 移回分组 11 应成功');

    // 5.3 混合传入后台附件(102) + 前台附件(201) 删除
    $mixedDel = dispatchPanelAction($app, 'deleteFiles', 1, 'POST', [], ['files' => [['aid' => 102], ['aid' => 201]]]);
    assertPanelSame(true, $mixedDel->getData()['status'] ?? false, '混合删除中的后台附件应删除成功');
    assertPanelTrue((int) Db::name('attachment')->where('aid', 102)->value('delete_time') > 0, '后台附件 102 应被软删除');
    assertPanelSame(0, (int) Db::name('attachment')->where('aid', 201)->value('delete_time'), '混合删除中的前台附件 201 绝不可被软删除');

    // ==================== 6. 分页限流（PaginationHelper::normalizeLimit） ====================
    $hugeLimitRes = dispatchPanelAction($app, 'getFilesByGroupIdList', 2, 'GET', ['module' => 'image', 'group_id' => 'all', 'limit' => 999999]);
    $hugeJson = json_decode((string) $hugeLimitRes->getContent(), true);
    $hugeData = $hugeJson['data']['file_list'] ?? [];
    assertPanelSame(PaginationHelper::MAX_LIMIT, (int) ($hugeData['per_page'] ?? 0), '超大 limit 必须被 PaginationHelper::normalizeLimit 限制为 MAX_LIMIT');

    $negLimitRes = dispatchPanelAction($app, 'getFilesByGroupIdList', 2, 'GET', ['module' => 'image', 'group_id' => 'all', 'limit' => -50]);
    $negJson = json_decode((string) $negLimitRes->getContent(), true);
    $negData = $negJson['data']['file_list'] ?? [];
    assertPanelSame(10, (int) ($negData['per_page'] ?? 0), '非法负 limit 应回退默认值 10');

    $badFilterGroup = dispatchPanelAction($app, 'getFilesByGroupIdList', 2, 'GET', ['module' => 'image', 'group_id' => 'bad_group']);
    assertPanelSame(false, $badFilterGroup->getData()['status'] ?? true, '列表接口应拒绝非 all 且非非负整数的 group_id');

    // ==================== 7. 编辑分组与删除分组（事务内同步重置归属后台附件 group_id = 0） ====================
    $editOk = dispatchPanelAction($app, 'editGalleryGroup', 1, 'POST', [], ['group_id' => 10, 'group_name' => '首页轮播']);
    assertPanelSame(true, $editOk->getData()['status'] ?? false, 'editGalleryGroup 应成功更新指定分组名称');
    assertPanelSame('首页轮播', (string) Db::name('attachment_group')->where('group_id', 10)->value('group_name'), '分组 10 名称应已更新');
    assertPanelSame('商品图', (string) Db::name('attachment_group')->where('group_id', 11)->value('group_name'), '其他分组 11 不应受影响');

    $delGroupOk = dispatchPanelAction($app, 'delGalleryGroup', 1, 'POST', [], ['group_id' => 10]);
    assertPanelSame(true, $delGroupOk->getData()['status'] ?? false, 'delGalleryGroup 应删除成功');
    assertPanelTrue((int) Db::name('attachment_group')->where('group_id', 10)->value('delete_time') > 0, '分组 10 应被软删除');
    assertPanelSame(0, (int) Db::name('attachment_group')->where('group_id', 11)->value('delete_time'), '分组 11 不应被误删');
    assertPanelSame(0, (int) Db::name('attachment')->where('aid', 101)->value('group_id'), '删除分组 10 后归属后台附件 101 的 group_id 必须重置为 0');
    assertPanelSame(11, (int) Db::name('attachment')->where('aid', 103)->value('group_id'), '其他分组 11 的后台附件 103 不应受影响');
    assertPanelSame(10, (int) Db::name('attachment')->where('aid', 201)->value('group_id'), '前台用户附件 201 不受后台分组删除重置影响');

    echo "ALL TESTS PASSED: admin_upload_panel_rbac_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    resetPanelAdminState();
    cleanupPanelTempDir($tmpDir);
}

exit($exitCode);
