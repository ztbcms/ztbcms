<?php

declare(strict_types=1);

use app\admin\controller\Config as ConfigController;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\facade\View;
use think\Request;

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

function assertXssTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertXssSame($expected, $actual, string $message): void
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

function cleanupXssTempDir(string $dir): void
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
            cleanupXssTempDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * 提取渲染后 HTML 中的所有 <script> 代码块，并校验不存在闭合标签逃逸；
 * 同时验证每个提取出的 JSON 字符串字面量可被正常解码且与原值一致。
 *
 * @param string $html   渲染后的 HTML
 * @param string $label  测试标签
 * @return string[]
 */
function extractAndVerifyScripts(string $html, string $label): array
{
    preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', $html, $matches);
    $scripts = $matches[1] ?? [];
    assertXssTrue(!empty($scripts), "{$label} 应包含 <script> 块");
    foreach ($scripts as $idx => $js) {
        assertXssTrue(
            stripos($js, '<script') === false && stripos($js, '</script') === false,
            "{$label} 第 {$idx} 个脚本块内不得出现未转义的 script 标签"
        );
        // 校验每个脚本块不含裸多行字符串破坏语法：检查 node 可用时直接做语法检查
        $nodeBin = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($nodeBin !== '') {
            $tmpJs = sys_get_temp_dir() . '/ztbcms_xss_js_check_' . uniqid('', true) . '.js';
            file_put_contents($tmpJs, $js);
            $output = [];
            $code = 0;
            exec(escapeshellarg($nodeBin) . ' --check ' . escapeshellarg($tmpJs) . ' 2>&1', $output, $code);
            @unlink($tmpJs);
            assertXssSame(0, $code, "{$label} 渲染后的 JS 存在语法错误: " . implode("\n", $output));
        }
    }
    return $scripts;
}

$tmpDir = sys_get_temp_dir() . '/ztbcms_admin_view_js_xss_' . uniqid('', true) . DIRECTORY_SEPARATOR;
@mkdir($tmpDir . 'cache', 0777, true);
@mkdir($tmpDir . 'temp', 0777, true);

$exitCode = 0;
$origGet = $_GET;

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

    $xssPayload = "';alert(document.domain);//</script><script>alert(1)</script>\"\\\n第二行&特殊";

    // ==================== 1. logs/userOperateLog.php 不再直插 GET 参数 ====================
    $_GET['source_type'] = $xssPayload;
    $_GET['source'] = "';alert('source');//";
    $logReq = new Request();
    $logReq->withGet($_GET);
    $app->instance('request', $logReq);

    $logHtml = View::fetch('logs/userOperateLog');
    assertXssTrue(strpos($logHtml, 'alert(document.domain)') === false, 'userOperateLog.php 渲染结果绝不能反射 GET source_type 载荷');
    assertXssTrue(strpos($logHtml, "alert('source')") === false, 'userOperateLog.php 渲染结果绝不能反射 GET source 载荷');
    assertXssTrue(strpos($logHtml, "source_type: ''") !== false && strpos($logHtml, "source: ''") !== false, 'userOperateLog.php 应初始化为空字符串交由 mounted() 读取');
    extractAndVerifyScripts($logHtml, 'logs/userOperateLog');

    // ==================== 2. config/editExtend.php 与 Config::editExtend() 多行 option + XSS 防护 ====================
    Db::execute('CREATE TABLE config_field (
        fid INTEGER PRIMARY KEY AUTOINCREMENT,
        fieldname VARCHAR(64) NOT NULL DEFAULT "",
        type VARCHAR(32) NOT NULL DEFAULT "input",
        setting TEXT,
        createtime INTEGER NOT NULL DEFAULT 0
    )');
    Db::name('config_field')->insert([
        'fid'       => 12,
        'fieldname' => "ext_key'\"\\</script>",
        'type'      => 'select',
        'setting'   => serialize([
            'title'  => $xssPayload,
            'tips'   => "提示'\"\\\n换行</script>",
            'option' => [
                ['title' => "选项A'1", 'value' => '1'],
                ['title' => '选项B"</script>', 'value' => '2'],
            ],
        ]),
        'createtime' => time(),
    ]);

    $cfgReq = new Request();
    $cfgReq->withServer(['REQUEST_METHOD' => 'GET'])
        ->withGet(['fid' => '12']);
    $cfgReq->setController('Config');
    $cfgReq->setAction('editExtend');
    $app->instance('request', $cfgReq);

    $cfgRef = new ReflectionClass(ConfigController::class);
    /** @var ConfigController $cfgController */
    $cfgController = $cfgRef->newInstanceWithoutConstructor();
    $editExtendResp = $cfgController->editExtend($cfgReq);
    $editExtendHtml = (string) $editExtendResp->getContent();
    $editExtendScripts = extractAndVerifyScripts($editExtendHtml, 'config/editExtend(有记录)');

    assertXssTrue(strpos($editExtendHtml, '</script><script>') === false, 'editExtend 不得包含未转义 </script><script>');
    // 校验 Config::editExtend 使用真实换行 implode("\n", $option)，经 json_encode 后在 JS 中为 \n 而非字面 \\n
    assertXssTrue(
        preg_match('/option:\s*(".*?")/', $editExtendScripts[0], $optMatch) === 1,
        'editExtend 脚本应输出合法 JSON 字符串格式的 option'
    );
    $decodedOption = json_decode($optMatch[1], true);
    assertXssSame("选项A'1|1\n选项B\"</script>|2", $decodedOption, 'editExtend option 应还原为真实换行分隔且保留原始字符');

    // 新建场景（$configField = null）正常渲染
    $emptyEditHtml = View::fetch('config/editExtend', ['configField' => null]);
    extractAndVerifyScripts($emptyEditHtml, 'config/editExtend(新建)');

    // ==================== 3. admin_manager/myBasicsInfo.php ====================
    $basicHtml = View::fetch('admin_manager/myBasicsInfo', [
        'user' => [
            'id'       => 7,
            'username' => "admin'\"</script>",
            'nickname' => "昵称\\\n第二行",
            'email'    => "a'b@example.com",
            'remark'   => $xssPayload,
        ],
    ]);
    $basicScripts = extractAndVerifyScripts($basicHtml, 'admin_manager/myBasicsInfo');
    assertXssTrue(preg_match('/remark:\s*(".*?")/', $basicScripts[0], $remarkMatch) === 1, 'myBasicsInfo 应输出 JSON 编码的 remark');
    assertXssSame($xssPayload, json_decode($remarkMatch[1], true), 'myBasicsInfo remark 解码后应与原始多行/引号文本完全一致');

    // ==================== 4. admin_manager/changePassword.php ====================
    $pwdHtml = View::fetch('admin_manager/changePassword', [
        'user' => [
            'username' => $xssPayload,
        ],
    ]);
    $pwdScripts = extractAndVerifyScripts($pwdHtml, 'admin_manager/changePassword');
    assertXssTrue(preg_match('/username:\s*(".*?")/', $pwdScripts[0], $userMatch) === 1, 'changePassword 应输出 JSON 编码的 username');
    assertXssSame($xssPayload, json_decode($userMatch[1], true), 'changePassword username 解码后应与原值一致');

    // ==================== 5. admin_manager/index.php（含反射 role_id 与损坏 UTF-8 兜底） ====================
    $idxHtml = View::fetch('admin_manager/index', [
        'role_id' => $xssPayload,
    ]);
    $idxScripts = extractAndVerifyScripts($idxHtml, 'admin_manager/index');
    assertXssTrue(preg_match('/role_id:\s*(".*?")/', $idxScripts[0], $roleMatch) === 1, 'admin_manager/index 应输出 JSON 编码的 role_id');
    assertXssSame($xssPayload, json_decode($roleMatch[1], true), 'admin_manager/index role_id 解码后应与原值一致');

    // 非法 UTF-8 字节序列下 JSON_INVALID_UTF8_SUBSTITUTE 兜底，不破坏 JS 语法
    $invalidUtf8Html = View::fetch('admin_manager/index', [
        'role_id' => "bad\xC3\x28utf8",
    ]);
    extractAndVerifyScripts($invalidUtf8Html, 'admin_manager/index(非法UTF-8)');

    echo "ALL TESTS PASSED: admin_view_js_xss_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    $_GET = $origGet;
    restore_error_handler();
    cleanupXssTempDir($tmpDir);
}

exit($exitCode);
