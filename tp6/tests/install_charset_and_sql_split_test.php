<?php

use app\install\service\InstallService;
use think\App;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertInstallCharset(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$exitCode = 0;
$tmpRoot = sys_get_temp_dir() . '/ztbcms-install-charset-' . bin2hex(random_bytes(8));

try {
    mkdir($tmpRoot . '/runtime/install', 0700, true);
    mkdir($tmpRoot . '/app/install', 0700, true);
    copy(dirname(__DIR__) . '/app/provider.php', $tmpRoot . '/app/provider.php');

    $app = new App(dirname(__DIR__));
    $app->initialize();
    $app->setRuntimePath($tmpRoot . '/runtime/');
    Config::set(['close' => true], 'log');
    require_once dirname(__DIR__) . '/vendor/topthink/framework/src/helper.php';
    require_once dirname(__DIR__) . '/app/common.php';

    // 1. 验证 config/database.php 在未配置 DB_CHARSET 时默认使用 utf8mb4
    $dbConfig = require dirname(__DIR__) . '/config/database.php';
    assertInstallCharset(
        ($dbConfig['connections']['mysql']['charset'] ?? null) === 'utf8mb4',
        'config/database.php 默认 charset 应为 utf8mb4'
    );

    // 2. 验证 InstallService::testDbConnection() 配置动态 install 连接时显式包含 charset=utf8mb4
    $service = new InstallService();
    $config = [
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_name' => 'ztbcms_test',
        'db_user' => 'root',
        'db_pwd' => 'secret',
        'db_prefix' => 'ztb_',
    ];
    // 即使连接失败（测试环境未必运行 MySQL），动态连接配置应已写入 utf8mb4
    $service->testDbConnection($config);
    $installConn = Config::get('database.connections.install');
    assertInstallCharset(
        is_array($installConn) && ($installConn['charset'] ?? null) === 'utf8mb4',
        'InstallService::testDbConnection 动态 install 连接必须设置 charset=utf8mb4'
    );

    // 3. 验证 extractTableName() 兼容 CREATE TEMPORARY TABLE 与可选库名前缀
    $extractMethod = new ReflectionMethod(InstallService::class, 'extractTableName');
    $extractMethod->setAccessible(true);
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE IF NOT EXISTS `ztb_users` (id int)') === 'ztb_users',
        '标准 CREATE TABLE 表名提取错误'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, "  CREATE TEMPORARY TABLE IF NOT EXISTS `demo_db`.`ztb_tmp` (id int)") === 'demo_db.ztb_tmp',
        'CREATE TEMPORARY TABLE 带库名前缀表名提取应保留库名'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE `demo_db` . `ztb_demo` (id int)') === 'demo_db.ztb_demo',
        '跨库表名点号两侧带空白时应完整提取库名与表名'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE `demo-db`.`ztb_demo` (id int)') === 'demo-db.ztb_demo',
        '跨库表名库名含连字符时应完整提取库名与表名'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE `bad`garbage (id int)') === '未知表',
        '无法完整解析的建表名不应截断返回错误表名'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE demo_db . 中文表 (id INT)') === 'demo_db.中文表',
        '跨库未加反引号的中文表名应完整提取为 demo_db.中文表，避免回退为 demo_db'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE demo_db . `bad`garbage (id INT)') === '未知表',
        '跨库表名后段非法时不应回退为库名'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE demo_db . @invalid (id INT)') === '未知表',
        '跨库表名含非法字符时不应回退为库名'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE demo_db . (id INT)') === '未知表',
        '跨库表名缺少表名段时不应回退为库名'
    );
    assertInstallCharset(
        $extractMethod->invoke($service, 'CREATE TABLE a.b.c (id INT)') === '未知表',
        '非法三段式建表名应返回未知表'
    );

    // 4. 验证 executeInstallStep() 对含 'CREATE TABLE' 字面量的 INSERT 不误判为建表，对 CREATE TEMPORARY TABLE 正确识别且不记录至永久表清理列表
    $sqliteConfig = [
        'default' => 'install',
        'connections' => [
            'install' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => 'ztb_',
                'charset' => 'utf8mb4',
            ],
        ],
    ];
    Config::set($sqliteConfig, 'database');
    Db::connect('install', true)->execute('CREATE TABLE `ztb_note` (id INTEGER PRIMARY KEY, body TEXT)');

    $mockService = new class extends InstallService {
        public $mockStatements = [];

        public function testDbConnection($config)
        {
            $keyProp = new ReflectionProperty(InstallService::class, 'verifiedDbConnectionKey');
            $keyProp->setAccessible(true);
            $keyProp->setValue($this, $this->createDbConnectionKey($config));
            return ['status' => true, 'data' => config('database.connections.install'), 'msg' => 'ok'];
        }

        public function hasExistingUserTable(string $dbName, string $dbPrefix): bool
        {
            return false;
        }

        protected function loadInstallSqlStatements($dbPrefix)
        {
            return $this->mockStatements;
        }
    };

    $mockService->mockStatements = [
        "INSERT INTO `ztb_note` (`id`, `body`) VALUES (1, 'CREATE TABLE fake_should_not_match')",
        "CREATE TEMPORARY TABLE `ztb_tmp_step` (id INTEGER)",
    ];

    $installParams = [
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_name' => 'ztbcms_test',
        'db_user' => 'root',
        'db_pwd' => 'secret',
        'db_prefix' => 'ztb_',
        'manager' => 'admin',
        'manager_pwd' => '123456',
        'manager_ckpwd' => '123456',
        'manager_email' => 'admin@example.com',
    ];

    $res = $mockService->executeInstallStep($installParams, 0, true);
    assertInstallCharset(
        ($res['status'] ?? false) === true,
        'executeInstallStep 应成功执行: ' . ($res['msg'] ?? '')
    );
    assertInstallCharset(
        ($res['data']['n'] ?? null) === 2,
        'INSERT 含 CREATE TABLE 文本不应作为单步停止，应推进到第 2 条 CREATE TEMPORARY TABLE 返回 n=2，实际: ' . json_encode($res)
    );
    assertInstallCharset(
        strpos((string) ($res['msg'] ?? ''), 'ztb_tmp_step') !== false,
        '返回消息应包含真实建表名 ztb_tmp_step，实际: ' . ($res['msg'] ?? '')
    );
    assertInstallCharset(
        (int) Db::name('note')->where('id', 1)->count() === 1,
        'INSERT 语句应已实际执行落库'
    );

    // 校验临时表未写入 created_tables，防止失败清理误删同名永久表
    $getStateMethod = new ReflectionMethod(InstallService::class, 'getInstallState');
    $getStateMethod->setAccessible(true);
    $state = $getStateMethod->invoke($mockService);
    assertInstallCharset(
        empty($state['created_tables']),
        'CREATE TEMPORARY TABLE 不应加入 created_tables 清理列表，实际: ' . json_encode($state['created_tables'] ?? null)
    );

    // 校验 quoteTableIdentifier() 保留 schema.table 分段引用
    $quoteMethod = new ReflectionMethod(InstallService::class, 'quoteTableIdentifier');
    $quoteMethod->setAccessible(true);
    assertInstallCharset(
        $quoteMethod->invoke($mockService, 'demo_db.ztb_demo') === '`demo_db`.`ztb_demo`',
        'quoteTableIdentifier 应分别反引号包裹库名与表名'
    );
    assertInstallCharset(
        $quoteMethod->invoke($mockService, 'demo-db.ztb_demo') === '`demo-db`.`ztb_demo`',
        'quoteTableIdentifier 应保留库名中的连字符'
    );
    assertInstallCharset(
        $quoteMethod->invoke($mockService, 'ztb_demo') === '`ztb_demo`',
        'quoteTableIdentifier 单表名引用错误'
    );
    assertInstallCharset(
        $quoteMethod->invoke($mockService, 'demo_db.中文表') === '`demo_db`.`中文表`',
        'quoteTableIdentifier 应正确包裹跨库中文表名'
    );

    echo "install_charset_and_sql_split_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_dir($tmpRoot)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($tmpRoot);
    }
}

exit($exitCode);
