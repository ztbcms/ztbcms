<?php

declare(strict_types=1);

use app\admin\controller\Login;
use app\common\libs\helper\ClientIpHelper;
use think\App;
use think\facade\Config;
use think\facade\Env;
use think\Request;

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

function assertAdminConfigTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

$exitCode = 0;
$originalAdminConfig = Config::get('admin');
$originalEnvBackup = [];
$envKeys = [
    'SECURITY_ADMIN_PANEL_SECURITY_CODE',
    'SECURITY_PROXY_SERVER_IPS',
    'SECURITY_PROXY_CLIENT_IP_HEADERS',
    'SECURITY_LOGIN_FAILED_TIME_INTERVAL',
    'SECURITY_LOGIN_FAILD_TIME_INTERVAL',
    'SECURITY_LOGIN_MAX_FAILED',
    'SECURITY_LOGIN_MAX_FAILD',
    'SECURITY_BAN_LOGIN_TIME',
    'SECURITY_LOGIN_ACCOUNT_FAILED_TIME_INTERVAL',
    'SECURITY_LOGIN_ACCOUNT_FAILD_TIME_INTERVAL',
    'SECURITY_LOGIN_ACCOUNT_MAX_FAILED',
    'SECURITY_LOGIN_ACCOUNT_MAX_FAILD',
    'SECURITY_LOGIN_ACCOUNT_BAN_TIME',
];

foreach ($envKeys as $k) {
    $originalEnvBackup[$k] = Env::get($k, null);
}

try {
    $rootPath = dirname(__DIR__);

    // 1. 应用级重复配置文件已移除，全局 config/admin.php 为唯一配置源
    $appAdminConfigFile = $rootPath . '/app/admin/config/admin.php';
    assertAdminConfigTest(!file_exists($appAdminConfigFile), 'tp6/app/admin/config/admin.php 必须已删除以避免覆盖全局 config/admin.php');

    $globalAdminConfigFile = $rootPath . '/config/admin.php';
    assertAdminConfigTest(is_file($globalAdminConfigFile), '全局 tp6/config/admin.php 必须存在');

    $loaded = include $globalAdminConfigFile;
    assertAdminConfigTest(is_array($loaded), '全局 config/admin.php 必须返回数组');

    $expectedKeys = [
        'cms_name',
        'cms_build',
        'cms_version',
        'application_version',
        'csrf_enabled',
        'admin_panel_security_code',
        'login_faild_time_interval',
        'login_max_faild',
        'ban_login_time',
        'login_account_faild_time_interval',
        'login_account_max_faild',
        'login_account_ban_time',
        'proxy_server_ips',
        'proxy_client_ip_headers',
    ];
    foreach ($expectedKeys as $key) {
        assertAdminConfigTest(array_key_exists($key, $loaded), "全局 config/admin.php 缺少配置键: {$key}");
    }

    // 2. 模拟 ThinkPHP MultiApp::loadApp('admin') 加载 app/admin/config/*.php 后，不得覆盖全局 admin 安全配置
    Config::set([
        'proxy_server_ips'                  => ['10.10.0.0/16'],
        'proxy_client_ip_headers'           => ['HTTP_X_FORWARDED_FOR'],
        'login_faild_time_interval'         => 12,
        'login_max_faild'                   => 7,
        'ban_login_time'                    => 45,
        'login_account_faild_time_interval' => 20,
        'login_account_max_faild'           => 8,
        'login_account_ban_time'            => 25,
        'admin_panel_security_code'         => 'SEC-CODE-195',
    ], 'admin');

    $adminAppConfigFiles = glob($rootPath . '/app/admin/config/*' . $app->getConfigExt()) ?: [];
    foreach ($adminAppConfigFiles as $file) {
        $app->config->load($file, pathinfo($file, PATHINFO_FILENAME));
    }

    assertAdminConfigTest(Config::get('admin.proxy_server_ips') === ['10.10.0.0/16'], '加载 admin 应用配置后 proxy_server_ips 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.proxy_client_ip_headers') === ['HTTP_X_FORWARDED_FOR'], '加载 admin 应用配置后 proxy_client_ip_headers 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.login_faild_time_interval') === 12, '加载 admin 应用配置后 login_faild_time_interval 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.login_max_faild') === 7, '加载 admin 应用配置后 login_max_faild 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.ban_login_time') === 45, '加载 admin 应用配置后 ban_login_time 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.login_account_faild_time_interval') === 20, '加载 admin 应用配置后 login_account_faild_time_interval 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.login_account_max_faild') === 8, '加载 admin 应用配置后 login_account_max_faild 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.login_account_ban_time') === 25, '加载 admin 应用配置后 login_account_ban_time 不得被静默覆盖');
    assertAdminConfigTest(Config::get('admin.admin_panel_security_code') === 'SEC-CODE-195', '加载 admin 应用配置后 admin_panel_security_code 不得被静默覆盖');

    // 3. 跨应用（admin / api）共享同一份 proxy_server_ips 与 ClientIpHelper 解析行为
    $req = new Request();
    $req->withServer([
        'REMOTE_ADDR'          => '10.10.1.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.42, 10.10.1.5',
    ]);
    assertAdminConfigTest(
        ClientIpHelper::getClientIp($req) === '203.0.113.42',
        '加载 admin 应用配置后 ClientIpHelper 仍应读取到全局受信代理配置并解析客户端 IP'
    );

    // 4. 验证 env() 覆盖能力（含逗号分隔列表、admin_panel_security_code、*_failed_* 优先于 *_faild_*）
    Env::set([
        'SECURITY_ADMIN_PANEL_SECURITY_CODE'          => 'env-secret-code',
        'SECURITY_PROXY_SERVER_IPS'                   => ' 10.0.0.0/8 , 172.16.0.1 , ',
        'SECURITY_PROXY_CLIENT_IP_HEADERS'            => 'HTTP_X_REAL_IP, HTTP_X_FORWARDED_FOR',
        'SECURITY_LOGIN_FAILD_TIME_INTERVAL'          => '9',
        'SECURITY_LOGIN_FAILED_TIME_INTERVAL'         => '11',
        'SECURITY_LOGIN_MAX_FAILD'                    => '6',
        'SECURITY_LOGIN_MAX_FAILED'                   => '',
        'SECURITY_BAN_LOGIN_TIME'                     => '40',
        'SECURITY_LOGIN_ACCOUNT_FAILED_TIME_INTERVAL' => '22',
        'SECURITY_LOGIN_ACCOUNT_MAX_FAILED'           => '4',
        'SECURITY_LOGIN_ACCOUNT_BAN_TIME'             => '18',
    ]);

    $envLoaded = include $globalAdminConfigFile;
    assertAdminConfigTest($envLoaded['admin_panel_security_code'] === 'env-secret-code', 'admin_panel_security_code 应支持 env 覆盖');
    assertAdminConfigTest($envLoaded['proxy_server_ips'] === ['10.0.0.0/8', '172.16.0.1'], 'proxy_server_ips 应正确解析逗号列表并去除空白');
    assertAdminConfigTest($envLoaded['proxy_client_ip_headers'] === ['HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'], 'proxy_client_ip_headers 应正确解析逗号列表');
    assertAdminConfigTest($envLoaded['login_faild_time_interval'] === 11, 'SECURITY_LOGIN_FAILED_TIME_INTERVAL 应优先于历史 SECURITY_LOGIN_FAILD_TIME_INTERVAL');
    assertAdminConfigTest($envLoaded['login_max_faild'] === 6, '规范环境变量留空时应回退历史 SECURITY_LOGIN_MAX_FAILD');
    assertAdminConfigTest($envLoaded['ban_login_time'] === 40, 'SECURITY_BAN_LOGIN_TIME 应生效');
    assertAdminConfigTest($envLoaded['login_account_faild_time_interval'] === 22, 'SECURITY_LOGIN_ACCOUNT_FAILED_TIME_INTERVAL 应生效');
    assertAdminConfigTest($envLoaded['login_account_max_faild'] === 4, 'SECURITY_LOGIN_ACCOUNT_MAX_FAILED 应生效');
    assertAdminConfigTest($envLoaded['login_account_ban_time'] === 18, 'SECURITY_LOGIN_ACCOUNT_BAN_TIME 应生效');

    // 5. 验证 Login 控制器读取配置时优先 *_failed_*，回退 *_faild_*
    $loginProbe = new class() extends Login {
        public function __construct()
        {
        }

        public function probeIntConfig(string $primary, string $legacy, int $default): int
        {
            return $this->getLoginSecurityIntConfig($primary, $legacy, $default);
        }
    };

    Config::set([
        'login_faild_time_interval'         => 9,
        'login_failed_time_interval'        => null,
        'login_max_faild'                   => 6,
        'login_max_failed'                  => null,
        'login_account_faild_time_interval' => 17,
        'login_account_failed_time_interval' => null,
        'login_account_max_faild'           => 8,
        'login_account_max_failed'          => null,
    ], 'admin');

    assertAdminConfigTest($loginProbe->probeIntConfig('login_failed_time_interval', 'login_faild_time_interval', 5) === 9, '未配置 *_failed_* 时应回退读取 *_faild_*');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_max_failed', 'login_max_faild', 5) === 6, '未配置 login_max_failed 时应回退读取 login_max_faild');

    Config::set([
        'login_failed_time_interval'         => 13,
        'login_max_failed'                   => 3,
        'login_account_failed_time_interval' => 19,
        'login_account_max_failed'           => 4,
    ], 'admin');

    assertAdminConfigTest($loginProbe->probeIntConfig('login_failed_time_interval', 'login_faild_time_interval', 5) === 13, '配置 login_failed_time_interval 后应优先生效');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_max_failed', 'login_max_faild', 5) === 3, '配置 login_max_failed 后应优先生效');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_account_failed_time_interval', 'login_account_faild_time_interval', 15) === 19, '配置 login_account_failed_time_interval 后应优先生效');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_account_max_failed', 'login_account_max_faild', 5) === 4, '配置 login_account_max_failed 后应优先生效');

    // 非法非正数配置回退默认值
    Config::set([
        'login_failed_time_interval' => 0,
        'login_faild_time_interval'  => -3,
    ], 'admin');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_failed_time_interval', 'login_faild_time_interval', 5) === 5, '非法非正数配置应回退默认值');

    echo "admin_config_single_source_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_array($originalAdminConfig)) {
        Config::set($originalAdminConfig, 'admin');
    }
    foreach ($originalEnvBackup as $k => $v) {
        Env::set($k, $v);
    }
}

exit($exitCode);
