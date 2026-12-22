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

$allEnvBefore = Env::get();
foreach ($envKeys as $k) {
    $originalEnvBackup[$k] = is_array($allEnvBefore) && array_key_exists($k, $allEnvBefore) ? $allEnvBefore[$k] : null;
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

    // 2. 分别模拟 MultiApp::loadApp('admin') 与 loadApp('api') 加载应用配置后，均不得覆盖全局 admin 安全配置
    $customGlobalConfig = [
        'proxy_server_ips'                  => ['10.10.0.0/16'],
        'proxy_client_ip_headers'           => ['HTTP_X_FORWARDED_FOR'],
        'login_faild_time_interval'         => 12,
        'login_max_faild'                   => 7,
        'ban_login_time'                    => 45,
        'login_account_faild_time_interval' => 20,
        'login_account_max_faild'           => 8,
        'login_account_ban_time'            => 25,
        'admin_panel_security_code'         => 'SEC-CODE-195',
    ];

    foreach (['admin', 'api'] as $appName) {
        $isolatedApp = new App($rootPath);
        $isolatedApp->initialize();
        $isolatedApp->config->set($customGlobalConfig, 'admin');

        $appConfigFiles = glob($rootPath . '/app/' . $appName . '/config/*' . $isolatedApp->getConfigExt()) ?: [];
        foreach ($appConfigFiles as $file) {
            $isolatedApp->config->load($file, pathinfo($file, PATHINFO_FILENAME));
        }

        assertAdminConfigTest($isolatedApp->config->get('admin.proxy_server_ips') === ['10.10.0.0/16'], "加载 {$appName} 应用配置后 proxy_server_ips 不得被覆盖");
        assertAdminConfigTest($isolatedApp->config->get('admin.proxy_client_ip_headers') === ['HTTP_X_FORWARDED_FOR'], "加载 {$appName} 应用配置后 proxy_client_ip_headers 不得被覆盖");
        assertAdminConfigTest($isolatedApp->config->get('admin.login_faild_time_interval') === 12, "加载 {$appName} 应用配置后 login_faild_time_interval 不得被覆盖");
        assertAdminConfigTest($isolatedApp->config->get('admin.admin_panel_security_code') === 'SEC-CODE-195', "加载 {$appName} 应用配置后 admin_panel_security_code 不得被覆盖");

        $req = new Request();
        $req->withServer([
            'REMOTE_ADDR'          => '10.10.1.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.42, 10.10.1.5',
        ]);
        // 将当前隔离容器绑定为静态 Facade 实例验证 ClientIpHelper
        $prevInstance = App::getInstance();
        App::setInstance($isolatedApp);
        try {
            assertAdminConfigTest(
                ClientIpHelper::getClientIp($req) === '203.0.113.42',
                "{$appName} 应用下 ClientIpHelper 应一致读取全局受信代理配置"
            );
        } finally {
            App::setInstance($prevInstance);
        }
    }

    // 3. 验证 env() 覆盖能力与非法代理 CIDR 过滤（防止非法前缀隐式降级为 /0）
    Env::set([
        'SECURITY_ADMIN_PANEL_SECURITY_CODE'          => 'env-secret-code',
        'SECURITY_PROXY_SERVER_IPS'                   => ' 10.0.0.0/8 , 172.16.0.1 , 10.0.0.1/ , 10.0.0.1/abc , 10.0.0.1/33 , 10.0.0.1/-1 , 192.168.1.1/32 , 0.0.0.0/0 , 2001:db8::/32 , 2001:db8::/129 , 2001:db8::1/128 , not-an-ip , 10.0.0.1/8/16 ',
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
    assertAdminConfigTest(
        $envLoaded['proxy_server_ips'] === ['10.0.0.0/8', '172.16.0.1', '192.168.1.1/32', '0.0.0.0/0', '2001:db8::/32', '2001:db8::1/128'],
        'proxy_server_ips 应保留合法 IP/CIDR 并过滤全部非法 CIDR 与非法 IP，实际: ' . json_encode($envLoaded['proxy_server_ips'])
    );
    assertAdminConfigTest($envLoaded['proxy_client_ip_headers'] === ['HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'], 'proxy_client_ip_headers 应正确解析逗号列表');
    assertAdminConfigTest($envLoaded['login_faild_time_interval'] === 11, 'SECURITY_LOGIN_FAILED_TIME_INTERVAL 应优先于历史键');
    assertAdminConfigTest($envLoaded['login_max_faild'] === 6, '规范环境变量留空时应回退历史键');
    assertAdminConfigTest($envLoaded['ban_login_time'] === 40, 'SECURITY_BAN_LOGIN_TIME 应生效');
    assertAdminConfigTest($envLoaded['login_account_faild_time_interval'] === 22, 'SECURITY_LOGIN_ACCOUNT_FAILED_TIME_INTERVAL 应生效');
    assertAdminConfigTest($envLoaded['login_account_max_faild'] === 4, 'SECURITY_LOGIN_ACCOUNT_MAX_FAILED 应生效');
    assertAdminConfigTest($envLoaded['login_account_ban_time'] === 18, 'SECURITY_LOGIN_ACCOUNT_BAN_TIME 应生效');

    // 4. 验证安全码环境变量不会因 ThinkPHP Env 布尔转换被破坏（保留 "false"/"off"/"true"/"on"/"0" 原样字符串）
    foreach (['false', 'off', 'true', 'on', '0', ''] as $rawCode) {
        Env::set('SECURITY_ADMIN_PANEL_SECURITY_CODE', $rawCode);
        $reloaded = include $globalAdminConfigFile;
        assertAdminConfigTest(
            $reloaded['admin_panel_security_code'] === $rawCode,
            "admin_panel_security_code 设为 '{$rawCode}' 时应保持原样字符串，实际: " . var_export($reloaded['admin_panel_security_code'], true)
        );
    }

    // 5. 验证环境变量与 Login 控制器严格正整数解析及新旧键回退完全一致
    $loginProbe = new class() extends Login {
        public function __construct()
        {
        }

        public function probeIntConfig(string $primary, string $legacy, int $default): int
        {
            return $this->getLoginSecurityIntConfig($primary, $legacy, $default);
        }
    };

    $invalidPrimaryCases = [
        '12x',
        '   ',
        '0',
        0,
        '-3',
        -3,
        '2.5',
        2.5,
        '1e3',
        'true',
        'false',
        true,
        false,
        '999999999999999999999999999999',
        ['10'],
        null,
    ];

    foreach ($invalidPrimaryCases as $idx => $invalidVal) {
        // 5a. 新键非法 + 旧键合法 -> 两处均回退到旧键 3
        Env::set('SECURITY_LOGIN_FAILED_TIME_INTERVAL', $invalidVal);
        Env::set('SECURITY_LOGIN_FAILD_TIME_INTERVAL', '3');
        $envRes = include $globalAdminConfigFile;
        assertAdminConfigTest(
            $envRes['login_faild_time_interval'] === 3,
            "env 用例 #{$idx}（新键非法）应回退合法旧键 3，实际: " . var_export($envRes['login_faild_time_interval'], true)
        );

        Config::set([
            'login_failed_time_interval' => $invalidVal,
            'login_faild_time_interval'  => 3,
        ], 'admin');
        $ctrlRes = $loginProbe->probeIntConfig('login_failed_time_interval', 'login_faild_time_interval', 5);
        assertAdminConfigTest(
            $ctrlRes === 3,
            "Login 用例 #{$idx}（新键非法）应回退合法旧键 3，实际: {$ctrlRes}"
        );

        // 5b. 新旧键均非法 -> 两处均回退默认值 5
        Env::set('SECURITY_LOGIN_FAILED_TIME_INTERVAL', $invalidVal);
        Env::set('SECURITY_LOGIN_FAILD_TIME_INTERVAL', $invalidVal);
        $envFallback = include $globalAdminConfigFile;
        assertAdminConfigTest(
            $envFallback['login_faild_time_interval'] === 5,
            "env 用例 #{$idx}（新旧均非法）应回退默认值 5，实际: " . var_export($envFallback['login_faild_time_interval'], true)
        );

        Config::set([
            'login_failed_time_interval' => $invalidVal,
            'login_faild_time_interval'  => $invalidVal,
        ], 'admin');
        $ctrlFallback = $loginProbe->probeIntConfig('login_failed_time_interval', 'login_faild_time_interval', 5);
        assertAdminConfigTest(
            $ctrlFallback === 5,
            "Login 用例 #{$idx}（新旧均非法）应回退默认值 5，实际: {$ctrlFallback}"
        );
    }

    // 5c. 合法规范键优先于合法历史键（支持整型与纯数字字符串）
    Config::set([
        'login_failed_time_interval'         => ' 13 ',
        'login_faild_time_interval'          => 9,
        'login_max_failed'                   => 3,
        'login_max_faild'                    => 6,
        'login_account_failed_time_interval' => 19,
        'login_account_faild_time_interval'  => 17,
        'login_account_max_failed'           => '4',
        'login_account_max_faild'            => 8,
    ], 'admin');

    assertAdminConfigTest($loginProbe->probeIntConfig('login_failed_time_interval', 'login_faild_time_interval', 5) === 13, '配置 login_failed_time_interval 后应优先生效');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_max_failed', 'login_max_faild', 5) === 3, '配置 login_max_failed 后应优先生效');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_account_failed_time_interval', 'login_account_faild_time_interval', 15) === 19, '配置 login_account_failed_time_interval 后应优先生效');
    assertAdminConfigTest($loginProbe->probeIntConfig('login_account_max_failed', 'login_account_max_faild', 5) === 4, '配置 login_account_max_failed 后应优先生效');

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
