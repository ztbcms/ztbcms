<?php

declare(strict_types=1);

use app\admin\libs\module\ModuleInstaller;
use app\admin\service\ModuleService;
use think\App;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertDep(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertDepSame($expected, $actual, string $message): void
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

function cleanupDepDir(string $dir): void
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
            cleanupDepDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = getmypid() . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
$tmpConsumerMod = 'tmpdepconsumer_' . $suffix;
$tmpConsumerDir = dirname(__DIR__) . '/app/' . $tmpConsumerMod;
$tmpRuntimeDir = sys_get_temp_dir() . '/ztbcms_mod_dep_' . $suffix . DIRECTORY_SEPARATOR;
@mkdir($tmpRuntimeDir . 'cache', 0777, true);

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tmpRuntimeDir);
    $app->initialize();

    Config::set([
        'default'         => 'mod_dep_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'mod_dep_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE module (
        module VARCHAR(64) PRIMARY KEY,
        modulename VARCHAR(64) NOT NULL DEFAULT "",
        sign VARCHAR(64) NOT NULL DEFAULT "",
        iscore INTEGER NOT NULL DEFAULT 0,
        disabled INTEGER NOT NULL DEFAULT 0,
        version VARCHAR(32) NOT NULL DEFAULT "1.0.0",
        setting TEXT,
        installtime INTEGER NOT NULL DEFAULT 0,
        updatetime INTEGER NOT NULL DEFAULT 0,
        listorder INTEGER NOT NULL DEFAULT 0
    )');

    // 1. normalizeDepends 单元测试：修复索引数组误取 $key 为模块名 + 统一小写
    $normalized = ModuleService::normalizeDepends([
        'Demo',
        'WeChat' => '^2.0.0',
        '  Qiniu  ' => '>=1.1.0',
    ]);
    assertDepSame(
        [
            ['module' => 'demo', 'version' => '1.0.0', 'valid' => true],
            ['module' => 'wechat', 'version' => '^2.0.0', 'valid' => true],
            ['module' => 'qiniu', 'version' => '>=1.1.0', 'valid' => true],
        ],
        $normalized,
        'normalizeDepends 应正确解析索引数组模块名、默认值 1.0.0 并统一转小写'
    );

    $badNormalized = ModuleService::normalizeDepends(['../evil' => '1.0.0', ['bad']]);
    assertDepSame(false, $badNormalized[0]['valid'], '非法依赖模块名必须标记 valid=false');
    assertDepSame(false, $badNormalized[1]['valid'], '非标量依赖模块名必须标记 valid=false');

    // 2. SemVer 版本约束解析器测试
    $cases = [
        ['1.0.0', '^1.0.0', true],
        ['1.5.2', '^1.0.0', true],
        ['0.0.1', '^1.0.0', false],
        ['2.0.0', '^1.0.0', false],
        ['0.2.5', '^0.2.3', true],
        ['0.3.0', '^0.2.3', false],
        ['0.0.3', '^0.0.3', true],
        ['0.0.4', '^0.0.3', false],
        ['1.2.9', '~1.2.3', true],
        ['1.3.0', '~1.2.3', false],
        ['1.9.0', '~1.2', true],
        ['2.0.0', '~1.2', false],
        ['2.11.0', '1.0.0', true],
        ['0.9.9', '1.2.0', false],
        ['1.5.0', '>=1.0.0 <2.0.0', true],
        ['2.0.0', '>=1.0.0 <2.0.0', false],
        ['2.1.0', '^1.0.0 || ^2.0.0', true],
        ['3.0.0', '^1.0.0 || ^2.0.0', false],
        ['1.2.3', '*', true],
        ['v1.5.0', '>=1.2.0', true],
        ['1.2.0', 'invalid-constraint', false],
        ['not-a-version', '^1.0.0', false],
        ['1.2.3', '^1 ||', false],
        ['1.2.3', 'bad || ^1', false],
        ['1.2.3', '>=1,,<2', false],
        ['1.2.3', '', false],
        ['01.2.3', '*', false],
        ['1.2.3-alpha..1', '*', false],
        ['1.2.3-01', '*', false],
        ['1.2.3+build-1', '=1.2.3', true],
        ['1.0.0-rc.1+build.5', '=1.0.0-rc.1', true],
        ['1.0.0-1', '<1.0.0', true],
        ['2.0.0-alpha.1', '^1.0.0', false],
        ['1.0.0-alpha.1', '<1.0.0-alpha.beta', true],
        ['1.2.3', '> = 1.2.3', false],
        ['1.2.3', '< = 1.2.3', false],
        ['1.2.3', '= = 1.2.3', false],
        ['1.2.3', '^1 || > = 9', false],
        ['1.5.0', '>= 1.0.0, < 2.0.0', true],
    ];
    foreach ($cases as [$installedVer, $constraint, $expected]) {
        assertDepSame(
            $expected,
            ModuleService::satisfiesVersionConstraint($installedVer, $constraint),
            "satisfiesVersionConstraint('{$installedVer}', '{$constraint}') 预期 " . var_export($expected, true)
        );
    }

    // 3. 端到端：getModuleInfo 依赖列表 + ModuleInstaller 大小写匹配与版本校验
    $writeConsumerConfig = static function (array $depend) use ($tmpConsumerDir, $tmpConsumerMod): void {
        @mkdir($tmpConsumerDir, 0755, true);
        $code = '<?php return ' . var_export([
            'modulename' => '依赖测试模块',
            'version'    => '1.0.0',
            'adaptation' => '4.0.0',
            'depend'     => $depend,
        ], true) . ';';
        file_put_contents($tmpConsumerDir . '/Config.inc.php', $code);
    };

    $moduleService = new ModuleService();
    $writeConsumerConfig(['DemoMod', 'WeChat' => '^2.0.0']);
    $info = $moduleService->getModuleInfo($tmpConsumerMod);
    assertDepSame(true, $info['status'], 'getModuleInfo 应成功');
    assertDepSame(
        [
            ['module' => 'demomod', 'version' => '1.0.0'],
            ['module' => 'wechat', 'version' => '^2.0.0'],
        ],
        $info['data']['depend_list'],
        'getModuleInfo depend_list 不得再出现数字下标作为模块名'
    );

    // 3a. 缺少依赖模块时拒绝安装
    $missingRes = (new ModuleInstaller($tmpConsumerMod))->run();
    assertDepSame(false, $missingRes['status'], '缺少依赖模块时必须拒绝安装');
    assertDep(strpos($missingRes['msg'], 'demomod') !== false, '报错信息应包含缺失的小写模块名');

    // 3b. 已安装但版本过低（0.0.1 vs ^2.0.0）时必须拒绝安装
    Db::name('module')->insertAll([
        ['module' => 'Demomod', 'modulename' => '演示依赖', 'version' => '1.2.0', 'installtime' => time()],
        ['module' => 'Wechat', 'modulename' => '微信', 'version' => '0.0.1', 'installtime' => time()],
    ]);
    $incompatRes = (new ModuleInstaller($tmpConsumerMod))->run();
    assertDepSame(false, $incompatRes['status'], '依赖版本不兼容（0.0.1 vs ^2.0.0）必须拒绝安装');
    assertDep(strpos($incompatRes['msg'], 'wechat') !== false && strpos($incompatRes['msg'], '版本不兼容') !== false, '报错信息应指明 wechat 版本不兼容');

    // 3c. 版本过高不满足 ^2.0.0（3.0.0）时也必须拒绝
    Db::name('module')->where('module', 'Wechat')->update(['version' => '3.0.0']);
    $tooHighRes = (new ModuleInstaller($tmpConsumerMod))->run();
    assertDepSame(false, $tooHighRes['status'], '依赖版本超出上限（3.0.0 vs ^2.0.0）必须拒绝安装');

    // 3d. 空约束（null / 空白串）不得绕过已安装版本合法性检查
    $writeConsumerConfig(['WeChat' => null, 'DemoMod' => '   ']);
    Db::name('module')->where('module', 'Wechat')->update(['version' => 'not-a-version']);
    $nullConstraintBadVer = (new ModuleInstaller($tmpConsumerMod))->run();
    assertDepSame(false, $nullConstraintBadVer['status'], '空约束遇到非法已安装版本必须拒绝安装');

    // 3e. 非数组 depend 声明（含顶层 null）必须 fail-closed 拒绝
    foreach (['invalid-depend', null] as $badDependVal) {
        $badTypeCode = '<?php return ' . var_export([
            'modulename' => '依赖测试模块',
            'version'    => '1.0.0',
            'adaptation' => '4.0.0',
            'depend'     => $badDependVal,
        ], true) . ';';
        file_put_contents($tmpConsumerDir . '/Config.inc.php', $badTypeCode);
        $badTypeRes = (new ModuleInstaller($tmpConsumerMod))->run();
        assertDepSame(false, $badTypeRes['status'], '非数组 depend 声明必须拒绝安装: ' . var_export($badDependVal, true));
    }

    // 3f. 满足混合大小写依赖约束后应成功安装
    $writeConsumerConfig(['DemoMod', 'WeChat' => '^2.0.0']);
    Db::name('module')->where('module', 'Wechat')->update(['version' => '2.11.0']);
    $okRes = (new ModuleInstaller($tmpConsumerMod))->run();
    assertDepSame(true, $okRes['status'], '满足所有依赖后 ModuleInstaller::run() 应成功');
    assertDepSame(1, (int) Db::name('module')->where('module', ucwords($tmpConsumerMod))->count(), '安装完成后应写入 module 记录');

    // 4. 视图 install.php v-if 判空修正核查
    $installView = (string) file_get_contents(dirname(__DIR__) . '/app/admin/view/module/install.php');
    assertDep(
        strpos($installView, 'v-if="!moduleInfo[\'depend_list\'] || moduleInfo[\'depend_list\'].length === 0"') !== false,
        'install.php 应使用长度判空显示依赖模块列表'
    );
    assertDep(
        strpos($installView, 'v-if="moduleInfo[\'depend_list\']"') === false,
        'install.php 不得再残留恒为 truthy 的数组判断'
    );

    echo "ALL TESTS PASSED: admin_module_dependency_check_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupDepDir($tmpConsumerDir);
    cleanupDepDir($tmpRuntimeDir);
}

exit($exitCode);
