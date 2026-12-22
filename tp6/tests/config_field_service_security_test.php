<?php

declare(strict_types=1);

use app\admin\controller\Config as ConfigController;
use app\admin\service\AdminConfigService;
use app\admin\service\ConfigFieldService;
use think\App;
use think\facade\Cache;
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

    // 2. 反序列化安全防护：顶层/嵌套对象、损坏串、自引用循环数组、过深嵌套数组、title/tips 为数组的历史脏数据
    $evilTopPayload = 'O:27:"ConfigFieldUnserializeProbe":0:{}';
    $evilNestedRaw = 'a:3:{s:5:"title";s:12:"正常标题";s:4:"evil";O:27:"ConfigFieldUnserializeProbe":0:{}s:6:"option";a:0:{}}';
    $selfRefRaw = 'a:1:{s:4:"loop";R:1;}';
    $deepNested = 'leaf';
    for ($d = 0; $d < 10; $d++) {
        $deepNested = ['nest' => $deepNested];
    }
    $deepNestedRaw = serialize($deepNested);
    $arrayTitleTipsRaw = serialize([
        'title'  => ['bad' => 'array'],
        'tips'   => ['another' => 'array'],
        'option' => [['title' => '正常项', 'value' => '1'], 'broken-item'],
    ]);

    Db::name('config_field')->insertAll([
        ['fid' => 1, 'fieldname' => 'evil_top', 'type' => 'input', 'setting' => $evilTopPayload, 'createtime' => 100],
        ['fid' => 2, 'fieldname' => 'evil_nested', 'type' => 'input', 'setting' => $evilNestedRaw, 'createtime' => 100],
        ['fid' => 3, 'fieldname' => 'corrupted_raw', 'type' => 'input', 'setting' => 'not-a-valid-serialized-string', 'createtime' => 100],
        ['fid' => 4, 'fieldname' => 'self_ref_loop', 'type' => 'input', 'setting' => $selfRefRaw, 'createtime' => 100],
        ['fid' => 5, 'fieldname' => 'deep_nested', 'type' => 'input', 'setting' => $deepNestedRaw, 'createtime' => 100],
        ['fid' => 6, 'fieldname' => 'array_title_tips', 'type' => 'select', 'setting' => $arrayTitleTipsRaw, 'createtime' => 100],
    ]);

    $listRes = $service->getConfigFielList();
    assertCfgFieldSec(($listRes['status'] ?? false) === true, 'getConfigFielList 面对恶意/循环引用/损坏序列化数据应安全返回');
    assertCfgFieldSec(ConfigFieldUnserializeProbe::$triggered === false, 'unserialize 禁止实例化任意类，不得触发 __wakeup/__destruct');

    $byFid = [];
    foreach ($listRes['data'] as $row) {
        $byFid[(int) $row['fid']] = $row['setting'];
    }
    assertCfgFieldSec($byFid[1] === [], '顶层恶意对象应降级为空数组');
    assertCfgFieldSec(($byFid[2]['title'] ?? '') === '正常标题' && !isset($byFid[2]['evil']), '嵌套恶意对象键应被剔除且保留合法标量字段');
    assertCfgFieldSec($byFid[3] === [], '损坏序列化串应安全降级为空数组');
    assertCfgFieldSec($byFid[4] === [], '自引用循环数组必须有界截断并降级为空数组');
    assertCfgFieldSec($byFid[5] === [], '超过最大嵌套深度的数组必须安全降级为空数组');
    assertCfgFieldSec(($byFid[6]['title'] ?? null) === '' && ($byFid[6]['tips'] ?? null) === '', '数组类型 title/tips 必须归一化为空字符串');

    $singleEvil = $service->getConfigField(1);
    assertCfgFieldSec(($singleEvil['status'] ?? false) === true && $singleEvil['data']['setting'] === [], 'getConfigField 同样必须安全过滤恶意序列化对象');
    assertCfgFieldSec(ConfigFieldUnserializeProbe::$triggered === false, 'getConfigField 不得触发恶意类反序列化');

    // 3. addOrUpdateConfigField PHP 8 健壮性：完全缺失 setting / setting 非数组 / 缺失 option / option 非法类型 / \r\n 换行
    $missingSettingRes = $service->addOrUpdateConfigField([
        'fieldname' => 'ext_missing_setting',
        'type'      => 'input',
    ]);
    assertCfgFieldSec(($missingSettingRes['status'] ?? false) === true, '完全缺失 setting 键时应正常保存默认结构');

    $nonArraySettingRes = $service->addOrUpdateConfigField([
        'fieldname' => 'ext_str_setting',
        'type'      => 'input',
        'setting'   => 'not-an-array',
    ]);
    assertCfgFieldSec(($nonArraySettingRes['status'] ?? false) === true, 'setting 为非数组标量时不应抛错并正常保存');

    $noOptionRes = $service->addOrUpdateConfigField([
        'fieldname' => 'ext_no_option',
        'type'      => 'input',
        'setting'   => ['title' => '无选项字段', 'option' => false],
    ]);
    assertCfgFieldSec(($noOptionRes['status'] ?? false) === true, '缺失或非法 option 时不应报 PHP 8 异常');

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

    // 3b. 同值重复保存（无字段变化，affected rows = 0）仍须返回成功
    $repeatSameRes = $service->addOrUpdateConfigField([
        'fid'       => (int) $crlfRow['fid'],
        'fieldname' => 'ext_crlf',
        'type'      => 'select',
        'setting'   => [
            'title'  => 'CRLF 选项',
            'tips'   => '换行兼容',
            'option' => "选项1|v1\n选项2|v2",
        ],
    ]);
    assertCfgFieldSec(($repeatSameRes['status'] ?? false) === true, '同值重复保存应正常返回成功');

    // 3c. 大量合法选项（400 个选项，1203 个节点）保存后读取应完整保留，不得被节点上限误清空
    $manyLines = [];
    for ($i = 1; $i <= 400; $i++) {
        $manyLines[] = "选项{$i}|v{$i}";
    }
    $manyAddRes = $service->addOrUpdateConfigField([
        'fieldname' => 'ext_many_options',
        'type'      => 'select',
        'setting'   => [
            'title'  => '大型选项集',
            'tips'   => '400项',
            'option' => implode("\n", $manyLines),
        ],
    ]);
    assertCfgFieldSec(($manyAddRes['status'] ?? false) === true, '400 个合法选项保存应成功');
    $manyRow = Db::name('config_field')->where('fieldname', 'ext_many_options')->findOrEmpty();
    $manyRead = $service->getConfigField($manyRow['fid']);
    assertCfgFieldSec(
        ($manyRead['status'] ?? false) === true
        && ($manyRead['data']['setting']['title'] ?? '') === '大型选项集'
        && count($manyRead['data']['setting']['option'] ?? []) === 400,
        '400 个合法选项读取后必须完整保留标题与全部选项'
    );

    // 3d. 重命名时若 config 表更新被忽略（模拟并发改名致影响 0 行），必须回滚且返回失败
    Db::execute("CREATE TRIGGER ignore_config_rename_race
        BEFORE UPDATE ON config
        WHEN OLD.varname = 'ext_many_options' AND NEW.varname = 'ext_many_options_raced'
        BEGIN
            SELECT RAISE(IGNORE);
        END");
    $raceRenameRes = $service->addOrUpdateConfigField([
        'fid'       => (int) $manyRow['fid'],
        'fieldname' => 'ext_many_options_raced',
        'type'      => 'select',
        'setting'   => ['title' => '并发改名'],
    ]);
    assertCfgFieldSec(($raceRenameRes['status'] ?? true) === false, '重命名时 config 表受影响 0 行必须回滚并返回失败');
    assertCfgFieldSec(
        (Db::name('config_field')->where('fid', $manyRow['fid'])->value('fieldname') ?? '') === 'ext_many_options',
        '并发改名回滚后 config_field 键名必须维持原值'
    );

    // 4. 更新分支事务保护：关联 config 记录缺失或触发更新异常时必须回滚且不清理缓存
    $sentinelKey = 'cfg_field_tx_cache_sentinel';
    Cache::tag(AdminConfigService::CacheTagName)->set($sentinelKey, 'keep-on-rollback');

    // 4a. 关联 config 表记录缺失时改名必须失败并回滚（不得造成两表脱节）
    Db::name('config')->where('varname', 'ext_str_setting')->delete();
    $strRow = Db::name('config_field')->where('fieldname', 'ext_str_setting')->findOrEmpty();
    $missingConfigUpdate = $service->addOrUpdateConfigField([
        'fid'       => (int) $strRow['fid'],
        'fieldname' => 'ext_str_setting_renamed',
        'type'      => 'textarea',
        'setting'   => ['title' => '关联缺失'],
    ]);
    assertCfgFieldSec(($missingConfigUpdate['status'] ?? true) === false, '关联 config 记录缺失时更新必须返回 status=false');
    $strRowAfter = Db::name('config_field')->where('fid', $strRow['fid'])->findOrEmpty();
    assertCfgFieldSec(($strRowAfter['fieldname'] ?? '') === 'ext_str_setting', '关联 config 缺失回滚后 config_field 键名不得改变');
    assertCfgFieldSec(Cache::get($sentinelKey) === 'keep-on-rollback', '更新失败回滚后不得清空配置缓存');

    // 4b. 更新 config 表触发数据库异常时 config_field 完整回滚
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
    assertCfgFieldSec(Cache::get($sentinelKey) === 'keep-on-rollback', '更新异常回滚后不得清空配置缓存');

    // 5. deleteConfigField 回滚必须返回 status=false（修复原误返 true 的 Bug），且数据与缓存不被破坏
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
    assertCfgFieldSec(Cache::get($sentinelKey) === 'keep-on-rollback', '删除回滚后不得清空配置缓存');

    // 正常删除有效扩展字段应成功、同步删除两表并清理配置缓存
    $delOkRes = $service->deleteConfigField((int) $crlfRow['fid']);
    assertCfgFieldSec(($delOkRes['status'] ?? false) === true, '正常删除扩展配置项应返回 status=true');
    assertCfgFieldSec(empty(Db::name('config_field')->where('fid', $crlfRow['fid'])->findOrEmpty()), '删除后 config_field 记录应已移除');
    assertCfgFieldSec(empty(Db::name('config')->where('varname', 'ext_crlf')->findOrEmpty()), '删除后 config 记录应已同步移除');
    assertCfgFieldSec(Cache::get($sentinelKey) === null, '删除提交成功后必须清理配置缓存');

    // 6. Config::editExtend() 对不存在或非法 fid（含 AJAX 与非 AJAX）返回 404，对历史数组 title/tips 真实视图渲染不报错
    /** @var ConfigController $cfgCtrl */
    $cfgCtrl = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
    foreach ([['fid' => '99999'], ['fid' => ['1']], ['fid' => 'abc']] as $badGet) {
        // AJAX 请求
        $reqAjax = new Request();
        $reqAjax->setMethod('GET');
        $reqAjax->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $reqAjax->withGet($badGet);
        $respAjax = $cfgCtrl->editExtend($reqAjax);
        assertCfgFieldSec($respAjax->getCode() === 404, 'AJAX Config::editExtend 对非法/不存在 fid 应返回 404: ' . json_encode($badGet));
        assertCfgFieldSec(($respAjax->getData()['status'] ?? true) === false, 'AJAX 请求非法/不存在 fid 应返回 status=false');

        // 非 AJAX 页面请求
        $reqPage = new Request();
        $reqPage->setMethod('GET');
        $reqPage->withServer(['REQUEST_METHOD' => 'GET']);
        $reqPage->withGet($badGet);
        $respPage = $cfgCtrl->editExtend($reqPage);
        assertCfgFieldSec($respPage->getCode() === 404, '非 AJAX Config::editExtend 对非法/不存在 fid 应返回 HTTP 404: ' . json_encode($badGet));
    }

    // 历史数组类型 title/tips（fid=6）执行真实视图模板渲染（getContent）不得在 PHP 8 下报 Array to string conversion
    $dirtyReq = new Request();
    $dirtyReq->setMethod('GET');
    $dirtyReq->setController('Config');
    $dirtyReq->setAction('editExtend');
    $dirtyReq->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/admin/Config/editExtend?fid=6']);
    $dirtyReq->withGet(['fid' => '6']);
    $app->instance('request', $dirtyReq);
    $dirtyResp = $cfgCtrl->editExtend($dirtyReq);
    $dirtyHtml = (string) $dirtyResp->getContent();
    assertCfgFieldSec($dirtyResp->getCode() === 200 && strpos($dirtyHtml, 'array_title_tips') !== false, '历史数组 title/tips 真实渲染 editExtend 视图应成功且无 PHP 8 异常');

    // 正常新建（无 fid）依然渲染 editExtend 视图
    $newReq = new Request();
    $newReq->setMethod('GET');
    $newReq->setController('Config');
    $newReq->setAction('editExtend');
    $newReq->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/admin/Config/editExtend']);
    $newReq->withGet([]);
    $app->instance('request', $newReq);
    $newResp = $cfgCtrl->editExtend($newReq);
    assertCfgFieldSec($newResp->getCode() === 200 && strpos((string) $newResp->getContent(), 'elForm') !== false, '无 fid 访问 Config::editExtend 应正常渲染新建视图');

    echo "config_field_service_security_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    cleanupCfgFieldDir($tmpCacheDir);
}

exit($exitCode);
