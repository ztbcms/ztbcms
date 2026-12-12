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

function assertMenuGetMenuListCleanup(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$exitCode = 0;

try {
    // 1. 验证旧重复 action Menu::getMenuList 仍不存在，且已拆出独立的 menuList / updateSort
    $ref = new ReflectionClass(Menu::class);
    assertMenuGetMenuListCleanup(
        !$ref->hasMethod('getMenuList'),
        'Menu::getMenuList 旧 action 不应存在'
    );
    foreach (['index', 'menuList', 'updateSort', 'menuAdd', 'menuEdit', 'menuDelete'] as $method) {
        assertMenuGetMenuListCleanup(
            $ref->hasMethod($method),
            "Menu::{$method} 应存在"
        );
    }

    Config::set([
        'default' => 'admin_menu_get_menu_list_cleanup_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'admin_menu_get_menu_list_cleanup_test' => [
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

    Db::name('menu')->insertAll([
        ['id' => 1, 'name' => '系统设置', 'parentid' => 0, 'app' => 'Admin', 'controller' => 'Setting', 'action' => 'index', 'listorder' => 1],
        ['id' => 2, 'name' => '菜单管理', 'parentid' => 1, 'app' => 'Admin', 'controller' => 'Menu', 'action' => 'index', 'listorder' => 1],
    ]);

    /** @var Menu $controller */
    $controller = $ref->newInstanceWithoutConstructor();

    // 2. 验证独立 GET /admin/Menu/menuList 返回层级列表
    $reqGet = new Request();
    $reqGet->withServer(['REQUEST_METHOD' => 'GET']);
    $app->instance('request', $reqGet);

    $res = $controller->menuList()->getData();
    assertMenuGetMenuListCleanup(
        ($res['status'] ?? false) === true && is_array($res['data']) && count($res['data']) === 2,
        'Menu::menuList GET 应返回 2 条菜单数据，实际为 ' . json_encode($res)
    );

    // 3. 验证非 GET 请求访问 Menu::menuList 被 405 拦截
    $reqPost = new Request();
    $reqPost->withServer(['REQUEST_METHOD' => 'POST']);
    $app->instance('request', $reqPost);

    $resp405 = $controller->menuList();
    assertMenuGetMenuListCleanup(
        $resp405->getCode() === 405 && $resp405->getHeader('Allow') === 'GET',
        'Menu::menuList POST 应返回 HTTP 405 且 Allow: GET'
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

echo "admin_menu_get_menu_list_cleanup_test passed\n";
