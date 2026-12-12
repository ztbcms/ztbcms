<?php

use think\App;
use think\facade\Config;
use think\facade\Db;
use think\Request;

use app\admin\controller\Menu;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertMenuUpdateTableCleanup(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$exitCode = 0;

try {
    // 1. 验证 Menu::updateTable 已移除，且保留核心方法与拆出的 updateSort / menuList
    $ref = new ReflectionClass(Menu::class);
    assertMenuUpdateTableCleanup(
        !$ref->hasMethod('updateTable'),
        'Menu::updateTable 应已移除'
    );
    foreach (['index', 'menuList', 'updateSort', 'menuAdd', 'menuEdit', 'menuDelete'] as $method) {
        assertMenuUpdateTableCleanup(
            $ref->hasMethod($method),
            "Menu::{$method} 应存在"
        );
    }

    Config::set([
        'default' => 'admin_menu_update_table_cleanup_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'admin_menu_update_table_cleanup_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE menu (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(64) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        parameter VARCHAR(255) NOT NULL DEFAULT "",
        type INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        icon VARCHAR(64) NOT NULL DEFAULT ""
    )');

    Db::name('menu')->insert([
        'id' => 1,
        'name' => '菜单管理',
        'parentid' => 0,
        'app' => 'Admin',
        'controller' => 'Menu',
        'action' => 'index',
        'listorder' => 0,
    ]);

    /** @var Menu $controller */
    $controller = $ref->newInstanceWithoutConstructor();

    // 2. 验证旧入口 POST Menu::index?_action=updateSort 已退役（返回 405 且数据不变）
    $reqLegacy = new Request();
    $reqLegacy->withServer(['REQUEST_METHOD' => 'POST'])->withPost([
        '_action' => 'updateSort',
        'id' => 1,
        'listorder' => 99,
    ]);
    $app->instance('request', $reqLegacy);

    $resLegacy = $controller->index();
    assertMenuUpdateTableCleanup(
        $resLegacy->getCode() === 405,
        '旧写入口 Menu::index POST 应返回 HTTP 405'
    );
    assertMenuUpdateTableCleanup(
        (int) Db::name('menu')->where('id', 1)->value('listorder') === 0,
        '旧写入口被拒后排序值应保持 0'
    );

    // 3. 验证独立 POST Menu::updateSort 正常更新排序
    $reqSuccess = new Request();
    $reqSuccess->withServer(['REQUEST_METHOD' => 'POST'])->withPost([
        'id' => 1,
        'listorder' => 88,
    ]);
    $app->instance('request', $reqSuccess);

    $resSuccess = $controller->updateSort()->getData();
    assertMenuUpdateTableCleanup(
        ($resSuccess['status'] ?? false) === true,
        'Menu::updateSort POST 应返回成功'
    );
    $updatedOrder = Db::name('menu')->where('id', 1)->value('listorder');
    assertMenuUpdateTableCleanup(
        (int) $updatedOrder === 88,
        '菜单排序值应已更新为 88，实际为 ' . var_export($updatedOrder, true)
    );

    // 4. 验证非法排序参数拦截
    $reqInvalid = new Request();
    $reqInvalid->withServer(['REQUEST_METHOD' => 'POST'])->withPost([
        'id' => 1,
        'listorder' => -1,
    ]);
    $app->instance('request', $reqInvalid);

    $resInvalid = $controller->updateSort()->getData();
    assertMenuUpdateTableCleanup(
        ($resInvalid['status'] ?? true) === false && ($resInvalid['msg'] ?? '') === '参数异常',
        'listorder < 0 时应拦截并返回「参数异常」'
    );
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "admin_menu_update_table_cleanup_test passed\n";
