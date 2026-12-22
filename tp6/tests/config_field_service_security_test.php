<?php

declare(strict_types=1);

use app\admin\controller\Config as ConfigController;
use app\admin\service\AdminConfigService;
use app\admin\service\ConfigFieldService;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);
set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertCfgFieldSec(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

class ConfigFieldUnserializeProbe
{
    public static bool $triggered = false;

    public function __wakeup(): void
    {
        self::$triggered = true;
    }

    public function __destruct()
    {
        self::$triggered = true;
    }
}

function cleanupCfgFieldDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            cleanupCfgFieldDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$tmpCacheDir = sys_get_temp_dir() . '/ztbcms_cfg_field_sec_' . getmypid() . '_' . uniqid('', true);
$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->initialize();
    $app->http->name('admin');
    $app->setAppPath($app->getBasePath() . 'admin' . DIRECTORY_SEPARATOR);

    configureIsolatedTestFileCache($tmpCacheDir);

    Config::set([
        'default'         => 'config_field_sec_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'config_field_sec_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config_field (
        fid INTEGER PRIMARY KEY AUTOINCREMENT,
        fieldname VARCHAR(64) NOT NULL,
        type VARCHAR(32) NOT NULL,
        setting TEXT NOT NULL,
        createtime INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL,
        info VARCHAR(128) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT NOT NULL DEFAULT ""
    )');

    // 1. 验证 AdminConfigService 已移除重复的 getConfigFielList()
    assertCfgFieldSec(!method_exists(AdminConfigService::class, 'getConfigFielList'), 'AdminConfigService 中重复的 getConfigFielList() 应已移除');

    $service = new ConfigFieldService();

    // 2. 反序列化对象注入防护：顶层序列化对象与嵌套数组中的序列化对象均不得触发 __wakeup/__destruct
    $evilTopPayload = 'O:27:"ConfigFieldUnserializeProbe":0:{}';
    // 构造嵌套恶意对象的序列化串（不实例化真实对象）
    $evilNestedRaw = 'a:3:{s:5:"title";s:12:"正常标题";s:4:"evil";O:27:"ConfigFieldUnserializeProbe":0:{}s:6:"option";a:0:{}}';

    Db::name('config_field')->insertAll([
        ['fid' => 1, 'fieldname' => 'evil_top', 'type' => 'input', 'setting' => $evilTopPayload, 'createtime' => 100],
        ['fid' => 2, 'fieldname' => 'evil_nested', 'type' => 'input', 'setting' => $evilNestedRaw, 'createtime' => 100],
        ['fid' => 3, 'fieldname' => 'corrupted_raw', 'type' => 'input', 'setting' => 'not-a-valid-serialized-string', 'createtime' => 100],
    ]);

    $listRes = $service->getConfigFielList();
    assertCfgFieldSec(($listRes['status'] ?? false) === true, 'getConfigFielList 面对恶意与损坏序列化数据应安全返回');
    assertCfgFieldSec(ConfigFieldUnserializeProbe::$triggered === false, 'unserialize 禁止实例化任意类，不得触发 __wakeup/__destruct');

    $byFid = [];
    foreach ($listRes['data'] as $row) {
        $byFid[(int) $row['fid']] = $row['setting'];
    }
    assertCfgFieldSec($byFid[1] === [], '顶层恶意对象应降级为空数组');
    assertCfgFieldSec(($byFid[2]['title'] ?? '') === '正常标题' && !isset($byFid[2]['evil']), '嵌套恶意对象键应被剔除且保留合法标量字段');
    assertCfgFieldSec($byFid[3] === [], '损坏序列化串应安全降级为空数组');

    $singleEvil = $service->getConfigField(1);
    assertCfgFieldSec(($singleEvil['status'] ?? false) === true && $singleEvil['data']['setting'] === [], 'getConfigField 同样必须安全过滤恶意序列化对象');
    assertCfgFieldSec(ConfigFieldUnserializeProbe::$triggered === false, 'getConfigField 不得触发恶意类反序列化');

    // 3. addOrUpdateConfigField PHP 8 健壮性：缺失 setting / 缺失 option / \r\n 换行
    $noOptionRes = $service->addOrUpdateConfigField([
        'fieldname' => 'ext_no_option',
        'type'      => 'input',
        'setting'   => ['title' => '无选项字段'],
    ]);
    assertCfgFieldSec(($noOptionRes['status'] ?? false) === true, '缺失 setting.option 时不应报 PHP 8 Undefined array key 崩溃');

    $crlfRes = $service->addOrUpdateConfigField([
        'fieldname' => 'ext_crlf',
        'type'      => 'select',
        'setting'   => [
            'title'  => 'CRLF 选项',
            'tips'   => '换行兼容',
            'option' => "选项1|v1\r\n选项2|v2\r\n\r\n非法无分隔行\r\n",
        ],
    ]);
    assertCfgFieldSec(($crlfRes['status'] ?? false) === true, '带 \r\n 换行的 option 应解析成功');
    $crlfRow = Db::name('config_field')->where('fieldname', 'ext_crlf')->findOrEmpty();
    $crlfDetail = $service->getConfigField($crlfRow['fid']);
    assertCfgFieldSec(
        ($crlfDetail['data']['setting']['option'] ?? null) === [
            ['title' => '选项1', 'value' => 'v1'],
            ['title' => '选项2', 'value' => 'v2'],
        ],
        'CRLF 选项解析应正确去除 \r 并过滤空行与无效行，实际: ' . json_encode($crlfDetail['data']['setting']['option'] ?? null)
    );

    // 4. 更新分支事务保护：当更新 config 表触发异常时，config_field 必须完整回滚，避免两表脱节
    Db::execute("CREATE TRIGGER abort_config_update
        BEFORE UPDATE ON config
        WHEN NEW.varname = 'ext_crlf_broken'
        BEGIN
            SELECT RAISE(ABORT, 'simulated config update failure');
        END");

    $updateFailRes = $service->addOrUpdateConfigField([
        'fid'       => (int) $crlfRow['fid'],
        'fieldname' => 'ext_crlf_broken',
        'type'      => 'radio',
        'setting'   => ['title' => '更新失败应回滚'],
    ]);
    assertCfgFieldSec(($updateFailRes['status'] ?? true) === false, '更新 config 表失败时必须返回 status=false');
    $afterRollbackRow = Db::name('config_field')->where('fid', $crlfRow['fid'])->findOrEmpty();
    assertCfgFieldSec(
        ($afterRollbackRow['fieldname'] ?? '') === 'ext_crlf' && ($afterRollbackRow['type'] ?? '') === 'select',
        '更新失败事务回滚后 config_field 必须保持原值，不得与 config 脱节'
    );

    // 5. deleteConfigField 回滚必须返回 status=false（修复原误返 true 的 Bug），且数据不丢失
    Db::execute("CREATE TRIGGER prevent_config_delete
        BEFORE DELETE ON config
        WHEN OLD.varname = 'ext_no_option'
        BEGIN
            SELECT RAISE(IGNORE);
        END");

    $noOptionRow = Db::name('config_field')->where('fieldname', 'ext_no_option')->findOrEmpty();
    $delFailRes = $service->deleteConfigField((int) $noOptionRow['fid']);
    assertCfgFieldSec(
        ($delFailRes['status'] ?? true) === false,
        'deleteConfigField 删除 config 失败回滚后必须返回 status=false，实际: ' . json_encode($delFailRes)
    );
    assertCfgFieldSec(
        !empty(Db::name('config_field')->where('fid', $noOptionRow['fid'])->findOrEmpty()),
        'deleteConfigField 回滚后 config_field 记录必须保留'
    );

    // 正常删除另一条有效扩展字段应成功并同时删除两表记录
    $delOkRes = $service->deleteConfigField((int) $crlfRow['fid']);
    assertCfgFieldSec(($delOkRes['status'] ?? false) === true, '正常删除扩展配置项应返回 status=true');
    assertCfgFieldSec(empty(Db::name('config_field')->where('fid', $crlfRow['fid'])->findOrEmpty()), '删除后 config_field 记录应已移除');
    assertCfgFieldSec(empty(Db::name('config')->where('varname', 'ext_crlf')->findOrEmpty()), '删除后 config 记录应已同步移除');

    // 6. Config::editExtend() 对不存在或非法 fid 返回 404，不触发 PHP 8 500 崩溃也不误入新建表单
    /** @var ConfigController $cfgCtrl */
    $cfgCtrl = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
    foreach ([['fid' => '99999'], ['fid' => ['1']], ['fid' => 'abc']] as $badGet) {
        $req = new Request();
        $req->setMethod('GET');
        $req->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $req->withGet($badGet);
        $resp = $cfgCtrl->editExtend($req);
        assertCfgFieldSec($resp->getCode() === 404, 'Config::editExtend 对非法/不存在 fid 应返回 404: ' . json_encode($badGet));
        assertCfgFieldSec(($resp->getData()['status'] ?? true) === false, 'AJAX 请求非法/不存在 fid 应返回 status=false');
    }

    // 正常新建（无 fid）依然渲染 editExtend 视图
    $newReq = new Request();
    $newReq->setMethod('GET');
    $newReq->withServer(['REQUEST_METHOD' => 'GET']);
    $newReq->withGet([]);
    $newResp = $cfgCtrl->editExtend($newReq);
    assertCfgFieldSec($newResp->getCode() === 200, '无 fid 访问 Config::editExtend 应正常渲染新建视图');

    echo "config_field_service_security_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    cleanupCfgFieldDir($tmpCacheDir);
}

exit($exitCode);
