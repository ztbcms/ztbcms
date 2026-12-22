<?php

use app\admin\controller\AdminMessage;
use app\admin\controller\Logs;
use app\admin\service\AdminUserService;
use app\common\libs\upload\AliyunDriver;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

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
 * @param string $message   失败消息
 * @return void
 */
function assertViewFixTrue(bool $condition, string $message): void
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
 * @param string $message  失败消息
 * @return void
 */
function assertViewFixSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' | expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true)
        );
    }
}

/**
 * 重置测试管理员登录态
 *
 * @param array $userInfo 管理员信息
 * @return void
 */
function setViewFixAdminUser(array $userInfo): void
{
    $service = AdminUserService::getInstance();
    $ref = new ReflectionObject($service);
    if ($ref->hasProperty('userInfo')) {
        $prop = $ref->getProperty('userInfo');
        $prop->setAccessible(true);
        $prop->isStatic() ? $prop->setValue(null, null) : $prop->setValue($service, null);
    }
    Session::set(AdminUserService::KEY_USER_ID, $userInfo['id'] ?? null);
    Session::set(AdminUserService::KEY_USER_INFO, $userInfo ?: null);
}

$tp6Root = dirname(__DIR__);
$cacheDir = sys_get_temp_dir() . '/ztbcms_view_fix_cache_' . getmypid() . '_' . uniqid('', true) . '/';
$exitCode = 0;

try {
    // 1. upload/panel/index.php & 本地 ali-oss SDK
    $sdkPath = $tp6Root . '/public/statics/admin/aliyun-oss/aliyun-oss-sdk-6.18.1.min.js';
    assertViewFixTrue(is_file($sdkPath), '缺少本地 ali-oss SDK 文件');
    $sdkContent = (string) file_get_contents($sdkPath);
    assertViewFixTrue(strlen($sdkContent) > 100000, '本地 ali-oss SDK 文件大小异常');
    assertViewFixTrue(strpos($sdkContent, 'multipartUpload') !== false, '本地 ali-oss SDK 应包含 multipartUpload');

    $nodeCheckOutput = [];
    $nodeCheckCode = 0;
    exec('node -c ' . escapeshellarg($sdkPath) . ' 2>&1', $nodeCheckOutput, $nodeCheckCode);
    assertViewFixSame(0, $nodeCheckCode, '本地 ali-oss SDK JS 语法校验失败: ' . implode("\n", $nodeCheckOutput));

    $uploadPanel = (string) file_get_contents($tp6Root . '/app/admin/view/upload/panel/index.php');
    assertViewFixTrue(strpos($uploadPanel, '<el-option label="未分组" value="0">未分组</el-option>') !== false, '未分组 option label 应为 未分组');
    assertViewFixTrue(strpos($uploadPanel, '<el-option label="0" value="0">') === false, '不应保留 label="0" 的未分组 option');
    assertViewFixTrue(strpos($uploadPanel, "type: 'false'") === false, 'upload/panel/index.php 不应包含非法 type: \'false\'');
    assertViewFixTrue(strpos($uploadPanel, '/statics/admin/aliyun-oss/aliyun-oss-sdk-6.18.1.min.js') !== false, 'upload/panel/index.php 应按需加载本地 ali-oss SDK');
    assertViewFixTrue(strpos($uploadPanel, 'ensureAliOssSdk()') !== false, 'Aliyun 直传分支应调用 ensureAliOssSdk()');
    assertViewFixTrue(strpos($uploadPanel, 'replace(/^https?:\\/\\//i, \'\')') !== false, 'Aliyun endpoint 应同时兼容 http:// 与 https://');

    // 1.1 AliyunDriver endpoint 协议规范化（裸域名 / http:// / https://）端到端回归
    $endpointCases = [
        ['raw' => 'oss-cn-hangzhou.aliyuncs.com', 'expectSsl' => false, 'expectSignScheme' => 'http'],
        ['raw' => 'http://oss-cn-hangzhou.aliyuncs.com', 'expectSsl' => false, 'expectSignScheme' => 'http'],
        ['raw' => 'https://oss-cn-hangzhou.aliyuncs.com/', 'expectSsl' => true, 'expectSignScheme' => 'https'],
        ['raw' => '  HTTPS://oss-cn-hangzhou.aliyuncs.com/  ', 'expectSsl' => true, 'expectSignScheme' => 'https'],
    ];
    foreach ($endpointCases as $case) {
        $rawEndpoint = $case['raw'];
        $driver = new AliyunDriver([
            'attachment_aliyun_endpoint' => $rawEndpoint,
            'attachment_aliyun_bucket' => 'demo-bucket',
            'attachment_aliyun_key_id' => 'dummy-ak',
            'attachment_aliyun_key_secret' => 'dummy-sk',
        ]);
        $driverRef = new ReflectionObject($driver);
        $regionProp = $driverRef->getProperty('regionId');
        $regionProp->setAccessible(true);
        $endpointProp = $driverRef->getProperty('endpoint');
        $endpointProp->setAccessible(true);

        assertViewFixSame('oss-cn-hangzhou.aliyuncs.com', $endpointProp->getValue($driver), "AliyunDriver endpoint 规范化失败: {$rawEndpoint}");
        assertViewFixSame('oss-cn-hangzhou', $regionProp->getValue($driver), "AliyunDriver regionId 生成错误: {$rawEndpoint}");
        assertViewFixSame(
            'https://demo-bucket.oss-cn-hangzhou.aliyuncs.com/a.jpg',
            $driver->getPublicUrl('a.jpg'),
            "AliyunDriver getPublicUrl 生成错误: {$rawEndpoint}"
        );

        $clientMethod = $driverRef->getMethod('createOssClient');
        $clientMethod->setAccessible(true);
        $ossClient = $clientMethod->invoke($driver);
        assertViewFixSame($case['expectSsl'], $ossClient->isUseSSL(), "AliyunDriver OssClient SSL 模式异常: {$rawEndpoint}");
        $signedUrl = $ossClient->signUrl('demo-bucket', 'a.jpg', 60);
        assertViewFixSame($case['expectSignScheme'], parse_url($signedUrl, PHP_URL_SCHEME), "AliyunDriver signUrl 协议异常: {$rawEndpoint}");
    }

    // 2. logs/userOperateLog.php 与 Logs::userOperateLog() 实测
    $userLogView = (string) file_get_contents($tp6Root . '/app/admin/view/logs/userOperateLog.php');
    assertViewFixTrue(strpos($userLogView, 'form.type') === false, 'userOperateLog.php 不应再使用失配的 form.type');
    assertViewFixTrue(strpos($userLogView, 'v-model="form.source_type"') !== false, 'userOperateLog.php 应绑定 form.source_type');
    assertViewFixTrue(strpos($userLogView, 'v-if="!lockSourceType"') !== false, 'userOperateLog.php 来源分类输入框应在未锁定 URL 参数时可见');
    assertViewFixTrue(strpos($userLogView, 'type: "GET"') !== false, 'userOperateLog.php 查询请求应使用 GET');
    assertViewFixTrue(strpos($userLogView, 'type: "POST"') === false, 'userOperateLog.php 查询请求不应使用 POST');
    assertViewFixTrue(strpos($userLogView, 'page: this.pagination.page') !== false, 'userOperateLog.php 请求应传递 pagination.page');
    assertViewFixTrue(strpos($userLogView, 'limit: this.pagination.limit') !== false, 'userOperateLog.php 请求应传递 pagination.limit');
    assertViewFixTrue(strpos($userLogView, '@click="handleSearch"') !== false, 'userOperateLog.php 筛选按钮应重置页码');

    configureIsolatedTestFileCache($cacheDir);
    Config::set([
        'default' => 'admin_views_fix_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'admin_views_fix_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE user_operate_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL DEFAULT 0,
        user_name VARCHAR(100) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        ip VARCHAR(64) NOT NULL DEFAULT "",
        source_type VARCHAR(100) NOT NULL DEFAULT "",
        source VARCHAR(100) NOT NULL DEFAULT "",
        content VARCHAR(255) NOT NULL DEFAULT ""
    )');

    Db::name('user_operate_log')->insertAll([
        ['id' => 1, 'user_id' => 10, 'user_name' => 'alice_admin', 'create_time' => 1700000100, 'ip' => '127.0.0.1', 'source_type' => 'adminmodule', 'source' => 'demo', 'content' => 'log1'],
        ['id' => 2, 'user_id' => 20, 'user_name' => 'bob_ops', 'create_time' => 1700000200, 'ip' => '10.0.0.2', 'source_type' => 'systemcfg', 'source' => 'site', 'content' => 'log2'],
        ['id' => 3, 'user_id' => 10, 'user_name' => 'alice_admin', 'create_time' => 1700000300, 'ip' => '127.0.0.1', 'source_type' => 'adminmodule', 'source' => 'news', 'content' => 'log3'],
        ['id' => 4, 'user_id' => 30, 'user_name' => 'alice_sub', 'create_time' => 1700000400, 'ip' => '10.0.0.3', 'source_type' => 'adminmodule', 'source' => 'demo', 'content' => 'log4'],
    ]);

    /** @var Logs $logsController */
    $logsController = (new ReflectionClass(Logs::class))->newInstanceWithoutConstructor();

    // POST 请求必须返回 405
    $postReq = new Request();
    $postReq->withServer(['REQUEST_METHOD' => 'POST'])->withPost(['_action' => 'getList']);
    $app->instance('request', $postReq);
    $postResp = $logsController->userOperateLog();
    assertViewFixSame(405, $postResp->getCode(), 'Logs::userOperateLog POST 请求应返回 405');

    // GET user_name 模糊查询
    $getNameReq = new Request();
    $getNameReq->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['_action' => 'getList', 'user_name' => 'alice', 'page' => 1, 'limit' => 2]);
    $app->instance('request', $getNameReq);
    $getNameData = $logsController->userOperateLog()->getData();
    assertViewFixSame(true, $getNameData['status'] ?? false, 'GET user_name 筛选应成功');
    assertViewFixSame(3, (int) ($getNameData['data']['total_items'] ?? 0), 'user_name=alice 应命中 3 条记录');
    assertViewFixSame(2, count($getNameData['data']['items'] ?? []), 'limit=2 第 1 页应返回 2 条');
    assertViewFixSame(1, (int) ($getNameData['data']['page'] ?? 0), '第 1 页 page 应为 1');

    // 第 2 页翻页生效
    $getPage2Req = new Request();
    $getPage2Req->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['_action' => 'getList', 'user_name' => 'alice', 'page' => 2, 'limit' => 2]);
    $app->instance('request', $getPage2Req);
    $getPage2Data = $logsController->userOperateLog()->getData();
    assertViewFixSame(1, count($getPage2Data['data']['items'] ?? []), 'limit=2 第 2 页应返回 1 条');
    assertViewFixSame(2, (int) ($getPage2Data['data']['page'] ?? 0), '第 2 页 page 应为 2');

    // GET user_id + source_type + 非标量参数容错（SQLite 默认不将 \ 视为 LIKE 转义符，故此处用无下划线值实测查询，另断言转义 SQL）
    $getFilterReq = new Request();
    $getFilterReq->withServer(['REQUEST_METHOD' => 'GET'])->withGet([
        '_action' => 'getList',
        'user_id' => '10',
        'source_type' => 'adminmodule',
        'ip' => ['bad'],
    ]);
    $app->instance('request', $getFilterReq);
    $getFilterData = $logsController->userOperateLog()->getData();
    assertViewFixSame(true, $getFilterData['status'] ?? false, '非标量 ip 参数不应触发异常');
    assertViewFixSame(2, (int) ($getFilterData['data']['total_items'] ?? 0), 'user_id=10 & source_type=adminmodule 应命中 2 条');

    // 验证包含下划线的 source_type 确实经 SqlHelper::escapeLike 转义（适配 MySQL）
    $getEscapedReq = new Request();
    $getEscapedReq->withServer(['REQUEST_METHOD' => 'GET'])->withGet([
        '_action' => 'getList',
        'source_type' => 'admin_module',
    ]);
    $app->instance('request', $getEscapedReq);
    $logsController->userOperateLog()->getData();
    assertViewFixTrue(strpos(Db::getLastSql(), 'admin\\\\_module') !== false, 'source_type 应经过 SqlHelper::escapeLike 转义');

    // 3. email/sendLog.php
    $sendLogView = (string) file_get_contents($tp6Root . '/app/admin/view/email/email/sendLog.php');
    assertViewFixTrue(strpos($sendLogView, 'form.to_mail') === false, 'sendLog.php 不应保留拼写错误的 form.to_mail');
    assertViewFixTrue(strpos($sendLogView, 'v-model="form.to_email"') !== false, 'sendLog.php 应绑定 form.to_email');
    assertViewFixTrue(strpos($sendLogView, 'handleSearch') !== false, 'sendLog.php 筛选应重置页码');

    // 4. upload/upload/setting.php
    $uploadSettingView = (string) file_get_contents($tp6Root . '/app/admin/view/upload/upload/setting.php');
    assertViewFixTrue(strpos($uploadSettingView, '<el-form-item label="水印位置" prop="watermarkpos">') !== false, '水印位置表单项 label/prop 应修正');
    assertViewFixTrue(strpos($uploadSettingView, '@click.prevent="selectWatermarkPos(1)"') !== false, '水印九宫格应使用 Vue @click.prevent');
    assertViewFixTrue(strpos($uploadSettingView, '@click.prevent="selectWatermarkPos(9)"') !== false, '水印九宫格第 9 格应使用 Vue @click.prevent');
    assertViewFixTrue(strpos($uploadSettingView, "$('#J_locate_list > li > a').click") === false, '不应保留失效的 jQuery #J_locate_list 点击绑定');
    assertViewFixTrue(strpos($uploadSettingView, 'prop="attachment_aliyun_is_direct"') !== false, 'oss-开启直传 prop 应修正');
    assertViewFixTrue(strpos($uploadSettingView, 'prop="attachment_aliyun_sts_role_arn"') !== false, 'oss-STS RoleArn prop 应修正');

    // 5. dashboard/index.php（源码断言 + Node 实跑逻辑验证）
    $dashboardView = (string) file_get_contents($tp6Root . '/app/admin/view/dashboard/index.php');
    assertViewFixTrue(strpos($dashboardView, 'window.__GLOBAL_ELEMENT_LOADING_INSTANCE_ENABLE = false') === false, 'dashboard 不应永久关闭全局 loading');
    assertViewFixTrue(strpos($dashboardView, 'global: false,') !== false, 'getAdminMessage 应使用 jQuery global: false');
    assertViewFixTrue(strpos($dashboardView, 'beforeDestroy: function ()') !== false, 'dashboard 应使用 Vue 2 beforeDestroy 钩子');
    assertViewFixTrue(strpos($dashboardView, 'unmount: function ()') === false, 'dashboard 不应保留 Vue 3 的 unmount 钩子');
    assertViewFixTrue(strpos($dashboardView, 'var menu3Items = menu3 && menu3[\'items\'] ? menu3[\'items\'] : []') !== false, 'dashboard 三级菜单展开应检查 menu3 items');

    $nodeDashboardTest = <<<'JS'
const fs = require('fs');
const assert = require('assert');
const src = fs.readFileSync(process.argv[2], 'utf8');

// 提取 hasRolePermission 函数体并实测大小写不敏感匹配
const permMatch = src.match(/hasRolePermission:\s*(function\s*\(access_router\)\s*\{[\s\S]*?\r?\n            \}),/);
assert(permMatch, '未找到 hasRolePermission 方法');
const hasRolePermission = eval('(' + permMatch[1] + ')');
const ctx = {
    roleAccessList: [
        { app: 'Admin', controller: 'Cache', action: 'Cache' },
        { app: 'admin', controller: 'Logs', action: '%' },
    ]
};
assert.strictEqual(hasRolePermission.call(ctx, '/admin/cache/cache'), true, '小写路由应匹配混合大小写权限');
assert.strictEqual(hasRolePermission.call(ctx, '/ADMIN/logs/userOperateLog'), true, '通配符 % 应大小写不敏感匹配');
assert.strictEqual(hasRolePermission.call(ctx, '/admin/other/index'), false, '无权限路由应返回 false');

// 提取 registerEvent / unregisterEvent 并验证同一个引用可以正确解绑
const regMatch = src.match(/registerEvent:\s*(function\s*\(\)\s*\{[\s\S]*?\r?\n            \}),/);
const unregMatch = src.match(/unregisterEvent:\s*(function\s*\(\)\s*\{[\s\S]*?\r?\n            \}),/);
assert(regMatch && unregMatch, '未找到 registerEvent/unregisterEvent');
const listeners = [];
global.window = {
    addEventListener(name, fn) { listeners.push({ name, fn }); },
    removeEventListener(name, fn) {
        const idx = listeners.findIndex(item => item.name === name && item.fn === fn);
        if (idx >= 0) listeners.splice(idx, 1);
    },
    __adminOpenNewFrame: null
};
const evCtx = {
    handleEvent_adminOpenNewFrame() {},
    _msgInitTimer: null,
    _msgPollTimer: null,
    registerEvent: eval('(' + regMatch[1] + ')'),
    unregisterEvent: eval('(' + unregMatch[1] + ')'),
};
evCtx.registerEvent();
assert.strictEqual(listeners.length, 1, '注册后应有 1 个监听');
evCtx.unregisterEvent();
assert.strictEqual(listeners.length, 0, '注销后监听应被完全移除');
console.log('node_dashboard_ok');
JS;
    $tmpJs = $cacheDir . 'dashboard_check.js';
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0777, true);
    }
    file_put_contents($tmpJs, $nodeDashboardTest);
    $nodeOut = [];
    $nodeCode = 0;
    exec('node ' . escapeshellarg($tmpJs) . ' ' . escapeshellarg($tp6Root . '/app/admin/view/dashboard/index.php') . ' 2>&1', $nodeOut, $nodeCode);
    assertViewFixSame(0, $nodeCode, 'dashboard Node 逻辑验证失败: ' . implode("\n", $nodeOut));
    assertViewFixTrue(strpos(implode("\n", $nodeOut), 'node_dashboard_ok') !== false, 'dashboard Node 逻辑验证未输出标记');

    // 6. login/index.php
    $loginView = (string) file_get_contents($tp6Root . '/app/admin/view/login/index.php');
    assertViewFixTrue(strpos($loginView, 'onkeydown="submitByEnter(event)"') !== false, 'login form 应传递 event 给 submitByEnter');
    assertViewFixTrue(strpos($loginView, 'onclick="refreshs()"></a>') === false, 'login 验证码 img 后不应有多余 </a>');
    assertViewFixTrue(strpos($loginView, '$(".default").click()') === false, 'submitByEnter 不应依赖 .default class');
    assertViewFixTrue(strpos($loginView, 'if (btn && !btn.disabled)') !== false, 'submitByEnter 应检查按钮 disabled 状态');
    assertViewFixTrue(strpos($loginView, 'password.trim()') === false, '登录密码不应调用 .trim() 裁剪首尾空格');

    // 7. admin_message/index.php + AdminMessage::readMsgAll() 联合验证
    $msgView = (string) file_get_contents($tp6Root . '/app/admin/view/admin_message/index.php');
    assertViewFixTrue(strpos($msgView, "postData.type = that.where.type;") !== false, 'doReadAll 应在存在非空 type 时透传 where.type');
    assertViewFixTrue(strpos($msgView, 'data: postData') !== false, 'doReadAll 应使用 postData 提交');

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
    Db::name('admin_message')->insertAll([
        ['id' => 1, 'title' => 'sys', 'content' => 'sys1', 'receiver' => '15', 'type' => 'system', 'read_status' => 0, 'read_time' => 0, 'create_time' => 1700000100],
        ['id' => 2, 'title' => 'ord', 'content' => 'ord1', 'receiver' => '15', 'type' => 'order', 'read_status' => 0, 'read_time' => 0, 'create_time' => 1700000200],
    ]);
    setViewFixAdminUser(['id' => 15, 'username' => 'msg_tester', 'role_id' => 1]);
    /** @var AdminMessage $msgController */
    $msgController = (new ReflectionClass(AdminMessage::class))->newInstanceWithoutConstructor();
    $readSysReq = new Request();
    $readSysReq->withServer(['REQUEST_METHOD' => 'POST'])->withPost(['type' => 'system']);
    $app->instance('request', $readSysReq);
    $readSysData = $msgController->readMsgAll()->getData();
    assertViewFixSame(true, $readSysData['status'] ?? false, 'readMsgAll(type=system) 应成功');
    assertViewFixSame(1, (int) Db::name('admin_message')->where('id', 1)->value('read_status'), 'system 消息应已读');
    assertViewFixSame(0, (int) Db::name('admin_message')->where('id', 2)->value('read_status'), 'order 消息不应被越界标记已读');
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    setViewFixAdminUser([]);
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

if ($exitCode === 0) {
    echo "admin_views_functional_fixes_test passed\n";
}
exit($exitCode);
