<?php

use app\common\command\cron\Run;
use app\admin\controller\cron\Dashboard;
use app\api\controller\Cron as ApiCron;
use app\common\cronscript\CronScript;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronModel;
use app\common\model\cron\CronSchedulingLogModel;
use app\common\service\cron\CronService;
use think\App;
use think\console\Input;
use think\console\Output;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;
use think\response\Json;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

/**
 * Web 调度密钥校验测试用任务脚本
 */
class CronWebSecretKeyTestTask extends CronScript
{
    /**
     * @var int 任务执行次数计数
     */
    public static int $executedCount = 0;

    /**
     * 执行测试任务
     *
     * @param mixed $cronId 任务 ID
     * @return array
     */
    public function run($cronId): array
    {
        self::$executedCount++;
        return self::createReturn(true, ['cron_id' => $cronId]);
    }
}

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

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertCronWebSecret(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$originalDbConfig = Config::get('database');
$originalCacheConfig = Config::get('cache');
$originalRuntimePath = $app->getRuntimePath();
$originalScriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;

$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_web_secret_test_' . uniqid('', true);
$tempRuntimeDir = $tempRoot . '/runtime';
$tempCacheDir = $tempRoot . '/cache';
mkdir($tempRuntimeDir, 0777, true);
mkdir($tempCacheDir, 0777, true);

try {
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);

    Config::set([
        'default' => 'cron_web_secret_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_web_secret_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    configureIsolatedTestFileCache($tempCacheDir);
    Cache::clear();

    Db::execute('CREATE TABLE cron_config (
        key VARCHAR(32) NOT NULL DEFAULT "" UNIQUE,
        value VARCHAR(256) NOT NULL DEFAULT "",
        title VARCHAR(32) NOT NULL DEFAULT "",
        descrption VARCHAR(32) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER DEFAULT 0,
        subject VARCHAR(50) NOT NULL DEFAULT "",
        loop_type VARCHAR(10) NOT NULL DEFAULT "",
        loop_daytime VARCHAR(50) NOT NULL DEFAULT "",
        cron_file VARCHAR(512) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');
    Db::execute('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        error_count INTEGER NOT NULL,
        cron_count INTEGER NOT NULL
    )');
    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0,
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        result INTEGER NOT NULL DEFAULT 0,
        use_time INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT
    )');

    // 仅插入 enable_cron，故意缺失 secret_key 配置行
    Db::name('cron_config')->insert([
        'key' => CronConfigModel::KEY_ENABLE_CRON,
        'value' => (string) CronConfigModel::ENABLE_YES,
        'title' => '是否启用',
        'descrption' => '1启动 0停止',
    ]);

    $now = time();
    $insertDueTask = function () use ($now): void {
        Db::name('cron')->where('cron_id', '>', 0)->delete();
        Db::name('cron')->insert([
            'cron_id' => 1,
            'type' => 0,
            'subject' => '密钥校验测试任务',
            'loop_type' => 'now',
            'loop_daytime' => '0-0-5',
            'cron_file' => CronWebSecretKeyTestTask::class,
            'isopen' => CronModel::OPEN_STATUS_ON,
            'created_time' => $now - 100,
            'modified_time' => $now - 100,
            'next_time' => $now - 30,
            'data' => '',
        ]);
    };

    $controller = new ApiCron($app);
    $callWebCron = static function ($secretKey) use ($controller): Json {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['cron_secret_key' => $secretKey]);
        return $controller->run($req);
    };
    $configModel = new CronConfigModel();
    $lockfile = runtime_path() . 'cron.lock';

    // 1. secret_key 配置行缺失：Web 调度应在获取锁和执行任务前被拒绝
    $insertDueTask();
    CronWebSecretKeyTestTask::$executedCount = 0;

    foreach (['', 'any_secret'] as $provided) {
        $resp = $callWebCron($provided);
        assertCronWebSecret($resp instanceof Json, 'Web 入口应返回 Json');
        $data = $resp->getData();
        assertCronWebSecret(
            ($data['used_time'] ?? -1) === 0 && ($data['msg'] ?? '') === 'Secret key invalidated',
            'secret_key 缺失时 Web 调度必须拒绝，实际: ' . json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    assertCronWebSecret(CronWebSecretKeyTestTask::$executedCount === 0, 'secret_key 缺失时任务不得执行');
    assertCronWebSecret(CronLogModel::count() === 0 && CronSchedulingLogModel::count() === 0, '被密钥拦截时不得写入任何日志');
    assertCronWebSecret(!file_exists($lockfile), '密钥校验失败应在获取锁之前结束');

    // 验证 CronConfigModel::getCronStatus() 在缺失时不抛警告且返回空入口 URL
    $statusMissing = $configModel->getCronStatus();
    assertCronWebSecret(($statusMissing['cron_entry_url'] ?? null) === '', 'secret_key 缺失时 cron_entry_url 应为空字符串');

    // 验证 CLI 在 secret_key 缺失时仍可独立运行
    $runCmd = new Run();
    $runCmd->setApp($app);
    $cliOut1 = new Output('buffer');
    $runCmd->run(new Input([]), $cliOut1);
    $cliText1 = $cliOut1->fetch();
    assertCronWebSecret(strpos($cliText1, 'Cron status: finish') !== false, 'secret_key 缺失时 CLI 应能独立运行: ' . $cliText1);
    assertCronWebSecret(CronWebSecretKeyTestTask::$executedCount === 1, 'CLI 应成功执行 1 次任务');

    // 2. secret_key 为空字符串或纯空白：Web 调度均应拒绝
    Db::name('cron_config')->insert([
        'key' => CronConfigModel::KEY_ENABLE_SECRET_KEY,
        'value' => '',
        'title' => '私钥',
        'descrption' => '',
    ]);

    foreach (['', '   ', "\f", "\u{3000}", "\u{00A0}", "\f \u{3000}\u{00A0}"] as $configuredEmpty) {
        Db::name('cron_config')
            ->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)
            ->update(['value' => $configuredEmpty]);

        $insertDueTask();
        CronWebSecretKeyTestTask::$executedCount = 0;

        foreach (['', '   ', $configuredEmpty, 'wrong_secret'] as $provided) {
            $resp = $callWebCron($provided);
            $data = $resp->getData();
            assertCronWebSecret(
                ($data['used_time'] ?? -1) === 0 && ($data['msg'] ?? '') === 'Secret key invalidated',
                'secret_key 为空/空白时 Web 调度必须拒绝，实际: ' . json_encode($data, JSON_UNESCAPED_UNICODE)
            );
        }
        assertCronWebSecret(CronWebSecretKeyTestTask::$executedCount === 0, 'secret_key 为空/空白时任务不得执行');

        $statusEmpty = $configModel->getCronStatus();
        assertCronWebSecret(($statusEmpty['cron_entry_url'] ?? null) === '', 'secret_key 为空/空白时 cron_entry_url 应为空字符串');
    }

    // 验证 CLI 在 secret_key 为空值时仍可独立运行
    Db::name('cron_config')
        ->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)
        ->update(['value' => '']);
    $cliOut2 = new Output('buffer');
    $runCmd->run(new Input([]), $cliOut2);
    $cliText2 = $cliOut2->fetch();
    assertCronWebSecret(strpos($cliText2, 'Cron status: finish') !== false, 'secret_key 为空值时 CLI 应能独立运行: ' . $cliText2);
    assertCronWebSecret(CronWebSecretKeyTestTask::$executedCount === 1, '空值下 CLI 应正常执行任务');

    // 3. secret_key 为有效值，传入空值或错误值应拒绝；传入正确值应执行
    Db::name('cron_config')
        ->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)
        ->update(['value' => 'valid_secret_2026']);

    $insertDueTask();
    CronWebSecretKeyTestTask::$executedCount = 0;

    foreach (['', 'wrong_secret', 'valid_secret_2026 '] as $badProvided) {
        $respBad = $callWebCron($badProvided);
        $dataBad = $respBad->getData();
        assertCronWebSecret(
            ($dataBad['used_time'] ?? -1) === 0 && ($dataBad['msg'] ?? '') === 'Secret key invalidated',
            '传入无效密钥 "' . $badProvided . '" 必须拒绝，实际: ' . json_encode($dataBad, JSON_UNESCAPED_UNICODE)
        );
    }
    assertCronWebSecret(CronWebSecretKeyTestTask::$executedCount === 0, '密钥错误时任务不得执行');

    $respGood = $callWebCron('valid_secret_2026');
    $dataGood = $respGood->getData();
    assertCronWebSecret(
        ($dataGood['msg'] ?? '') === 'Cron status: finish',
        '传入正确密钥时应完成调度，实际: ' . json_encode($dataGood, JSON_UNESCAPED_UNICODE)
    );
    assertCronWebSecret(CronWebSecretKeyTestTask::$executedCount === 1, '传入正确密钥时应执行 1 次任务');

    // Web 入口传入数组（如 ?cron_secret_key[]=1）不得触发警告或抛异常，应返回 Secret key invalidated
    $insertDueTask();
    CronWebSecretKeyTestTask::$executedCount = 0;
    $respArray = $callWebCron(['invalid_array']);
    $dataArray = $respArray->getData();
    assertCronWebSecret(
        ($dataArray['used_time'] ?? -1) === 0 && ($dataArray['msg'] ?? '') === 'Secret key invalidated',
        'Web 入口传入数组参数时应拒绝且不抛异常，实际: ' . json_encode($dataArray, JSON_UNESCAPED_UNICODE)
    );
    assertCronWebSecret(CronWebSecretKeyTestTask::$executedCount === 0, '数组参数时任务不得执行');

    $statusValid = $configModel->getCronStatus();
    assertCronWebSecret(
        strpos((string) ($statusValid['cron_entry_url'] ?? ''), 'cron_secret_key=valid_secret_2026') !== false,
        '配置有效密钥后 cron_entry_url 应使用查询参数传递密钥'
    );

    // 验证非空白 Unicode 密钥（含私用区字符与中文）不被误判为空白，保存及鉴权均原样生效
    foreach (["\u{E000}", "\u{E000}secret_unicode\u{E000}", '中文密钥+A&B'] as $unicodeSecret) {
        Db::name('cron_config')
            ->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)
            ->update(['value' => $unicodeSecret]);
        $insertDueTask();
        CronWebSecretKeyTestTask::$executedCount = 0;

        $respUni = $callWebCron($unicodeSecret);
        $dataUni = $respUni->getData();
        assertCronWebSecret(
            ($dataUni['msg'] ?? '') === 'Cron status: finish' && CronWebSecretKeyTestTask::$executedCount === 1,
            '非空白 Unicode 密钥应正常通过 Web 鉴权并执行 1 次任务，实际: ' . json_encode($dataUni, JSON_UNESCAPED_UNICODE)
        );
        $statusUni = $configModel->getCronStatus();
        assertCronWebSecret(
            ($statusUni['cron_entry_url'] ?? '') !== '',
            '非空白 Unicode 密钥应生成非空 cron_entry_url'
        );
    }

    // 4. Dashboard::setCronSecretKey 应兼容缺失行、并发唯一键冲突重试、重复保存、Unicode 空白修剪与数组拦截
    Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->delete();
    $dashboardRef = new ReflectionClass(Dashboard::class);
    /** @var Dashboard $dashboard */
    $dashboard = $dashboardRef->newInstanceWithoutConstructor();

    // 4.1 模拟缺失行首次保存时发生并发唯一键冲突，验证 catch 重试分支恢复并更新为最新值
    $raceArmed = true;
    $raceTriggered = false;
    $app->event->listen('model.' . CronConfigModel::class . '.BeforeInsert', function () use (&$raceArmed, &$raceTriggered): void {
        if ($raceArmed) {
            $raceArmed = false;
            $raceTriggered = true;
            Db::name('cron_config')->insert([
                'key' => CronConfigModel::KEY_ENABLE_SECRET_KEY,
                'value' => 'concurrent_winner_secret',
                'title' => '私钥',
                'descrption' => '',
            ]);
        }
    });
    $raceReq = new Request();
    $raceReq->withServer(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    $raceReq->setMethod('POST');
    $raceReq->withPost([
        '_action' => 'setCronSecretKey',
        'secret_key' => "\u{E000}race_final_secret\u{E000}",
    ]);
    $app->instance('request', $raceReq);
    $raceRes = $dashboard->index($raceReq);
    assertCronWebSecret($raceTriggered === true, '并发唯一键冲突测试应触发 BeforeInsert 模拟竞态');
    assertCronWebSecret(($raceRes['status'] ?? false) === true, '并发唯一键冲突时 setCronSecretKey 重试分支应返回成功');
    assertCronWebSecret(
        Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->count() === 1
        && Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value') === "\u{E000}race_final_secret\u{E000}",
        '并发冲突重试后应仅保留 1 条记录，且保留私用区非空白 Unicode 字符不被裁掉'
    );

    // 4.2 再次清空后验证正常首次插入及 Unicode 空白修剪
    Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->delete();
    $saveReq = new Request();
    $saveReq->withServer(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    $saveReq->setMethod('POST');
    $saveReq->withPost([
        '_action' => 'setCronSecretKey',
        'secret_key' => "\u{3000} new_trimmed_secret.html \u{00A0}",
    ]);
    $app->instance('request', $saveReq);
    $saveRes = $dashboard->index($saveReq);
    assertCronWebSecret(($saveRes['status'] ?? false) === true, 'setCronSecretKey 在配置行缺失时也应保存成功');
    assertCronWebSecret(
        Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value') === 'new_trimmed_secret.html',
        'setCronSecretKey 应保存去除 Unicode 空白后的密钥'
    );

    // 重复保存（行已存在）及数组非法输入拦截（保留原配置）
    $saveReq2 = new Request();
    $saveReq2->withServer(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    $saveReq2->setMethod('POST');
    $saveReq2->withPost([
        '_action' => 'setCronSecretKey',
        'secret_key' => 'second_secret.html',
    ]);
    $app->instance('request', $saveReq2);
    $saveRes2 = $dashboard->index($saveReq2);
    assertCronWebSecret(($saveRes2['status'] ?? false) === true, 'setCronSecretKey 重复保存应成功');
    assertCronWebSecret(
        Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->count() === 1
        && Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value') === 'second_secret.html',
        '重复保存后应仅保留 1 条记录并更新为最新密钥'
    );

    $badTypeReq = new Request();
    $badTypeReq->withServer(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
    $badTypeReq->setMethod('POST');
    $badTypeReq->withPost([
        '_action' => 'setCronSecretKey',
        'secret_key' => ['bad_array'],
    ]);
    $app->instance('request', $badTypeReq);
    $badTypeRes = $dashboard->index($badTypeReq);
    assertCronWebSecret(($badTypeRes['status'] ?? true) === false, 'setCronSecretKey 传入数组时应返回失败');
    assertCronWebSecret(
        Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value') === 'second_secret.html',
        'setCronSecretKey 拒绝非字符串输入时不得覆盖原密钥'
    );

    // 5. 验证含 .html 后缀的密钥经新入口 cron_entry_url (/api/cron/run) 与真实 ThinkPHP 路由绑定后能正常调度，
    //    以及 POST 传参、数组参数拒绝、未匹配路径 404 与关闭状态拦截
    $insertDueTask();
    CronWebSecretKeyTestTask::$executedCount = 0;
    $htmlStatus = $configModel->getCronStatus();
    $entryUrl = (string) ($htmlStatus['cron_entry_url'] ?? '');
    $normalizedEntryUrl = preg_replace('#^https?:///#', 'http://localhost/', $entryUrl);
    $parsedUrl = parse_url((string) $normalizedEntryUrl);
    assertCronWebSecret(is_array($parsedUrl), 'getCronStatus 生成的 URL 应可解析，实际 URL: ' . $entryUrl);
    assertCronWebSecret(
        ($parsedUrl['path'] ?? '') === '/api/cron/run',
        'getCronStatus 生成的 HTTP 调度路径应切换为 /api/cron/run，实际 URL: ' . $entryUrl
    );
    parse_str((string) ($parsedUrl['query'] ?? ''), $parsedQuery);
    assertCronWebSecret(
        ($parsedQuery['cron_secret_key'] ?? '') === 'second_secret.html',
        'getCronStatus 生成的 URL 应完整保留 .html 后缀密钥，实际 URL: ' . $entryUrl
    );

    $_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__) . '/public/index.php';
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);
    $app->http->name('');
    $app->http->setBind(false);

    $httpReq = new Request();
    $httpReq->withServer([
        'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'],
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => ($parsedUrl['path'] ?? '/api/cron/run') . '?' . ($parsedUrl['query'] ?? ''),
        'REMOTE_ADDR' => '127.0.0.1',
    ]);
    $httpReq->setMethod('GET');
    $httpReq->setPathinfo(ltrim((string) ($parsedUrl['path'] ?? 'api/cron/run'), '/'));
    $httpReq->withGet($parsedQuery);
    $httpResp = $app->http->run($httpReq);
    $httpData = json_decode((string) $httpResp->getContent(), true);
    assertCronWebSecret(
        $httpResp->getCode() === 200
        && ($httpData['msg'] ?? '') === 'Cron status: finish'
        && array_key_exists('used_time', $httpData)
        && CronWebSecretKeyTestTask::$executedCount === 1,
        '经由生成的 /api/cron/run URL 和真实路由调度 .html 后缀密钥应执行 1 次任务，实际: ' . (string) $httpResp->getContent()
    );

    // 5.1 POST /api/cron/run 通过表单参数传递密钥同样应正常调度
    $insertDueTask();
    CronWebSecretKeyTestTask::$executedCount = 0;
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);
    $app->http->name('');
    $app->http->setBind(false);
    $httpPostReq = new Request();
    $httpPostReq->withServer([
        'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'],
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/api/cron/run',
        'REMOTE_ADDR' => '127.0.0.1',
    ]);
    $httpPostReq->setMethod('POST');
    $httpPostReq->setPathinfo('api/cron/run');
    $httpPostReq->withPost(['cron_secret_key' => 'second_secret.html']);
    $httpPostResp = $app->http->run($httpPostReq);
    $httpPostData = json_decode((string) $httpPostResp->getContent(), true);
    assertCronWebSecret(
        $httpPostResp->getCode() === 200
        && ($httpPostData['msg'] ?? '') === 'Cron status: finish'
        && CronWebSecretKeyTestTask::$executedCount === 1,
        'POST /api/cron/run 携带有效密钥应执行 1 次任务，实际: ' . (string) $httpPostResp->getContent()
    );

    // 5.2 /api/cron/run 传入数组参数安全返回拒绝
    $insertDueTask();
    CronWebSecretKeyTestTask::$executedCount = 0;
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);
    $app->http->name('');
    $app->http->setBind(false);

    $httpBadArrayReq = new Request();
    $httpBadArrayReq->withServer([
        'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'],
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/api/cron/run?cron_secret_key[]=1',
        'REMOTE_ADDR' => '127.0.0.1',
    ]);
    $httpBadArrayReq->setMethod('GET');
    $httpBadArrayReq->setPathinfo('api/cron/run');
    $httpBadArrayReq->withGet(['cron_secret_key' => ['1']]);
    $httpBadArrayResp = $app->http->run($httpBadArrayReq);
    $httpBadArrayData = json_decode((string) $httpBadArrayResp->getContent(), true);
    assertCronWebSecret(
        $httpBadArrayResp->getCode() === 200
        && ($httpBadArrayData['msg'] ?? '') === 'Secret key invalidated'
        && CronWebSecretKeyTestTask::$executedCount === 0,
        '真实路由 /api/cron/run 传入数组参数应返回 Secret key invalidated 且不执行任务，实际: ' . (string) $httpBadArrayResp->getContent()
    );

    // 5.3 验证未匹配子路径 /api/cron/unknown 返回 404，且 ApiCron 在关闭状态下返回 Cron status: stop
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);
    $app->http->name('');
    $app->http->setBind(false);
    $unknownCronReq = new Request();
    $unknownCronReq->withServer([
        'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'],
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/api/cron/unknown',
        'REMOTE_ADDR' => '127.0.0.1',
    ]);
    $unknownCronReq->setMethod('GET');
    $unknownCronReq->setPathinfo('api/cron/unknown');
    $unknownCronResp = $app->http->run($unknownCronReq);
    assertCronWebSecret(
        $unknownCronResp->getCode() === 404,
        '未匹配的 /api/cron/unknown 应返回 404，实际 HTTP 状态码: ' . $unknownCronResp->getCode()
    );

    Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_CRON)->update(['value' => (string) CronConfigModel::ENABLE_NO]);
    $disabledReq = new Request();
    $disabledReq->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['cron_secret_key' => 'second_secret.html']);
    $apiCronCtrl = new ApiCron($app);
    $disabledData = $apiCronCtrl->run($disabledReq)->getData();
    assertCronWebSecret(
        ($disabledData['msg'] ?? '') === 'Cron status: stop' && ($disabledData['used_time'] ?? -1) === 0,
        '关闭计划任务时 /api/cron/run 应返回 Cron status: stop 与 used_time=0'
    );
    Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_CRON)->update(['value' => (string) CronConfigModel::ENABLE_YES]);

    // 6. 验证安装 SQL 默认密钥仍为空字符串（不写死静态默认密钥）
    $commonSql = file_get_contents(dirname(__DIR__) . '/app/common/install/Common.sql');
    assertCronWebSecret(
        is_string($commonSql) && preg_match("/\('secret_key',\s*''/", $commonSql) === 1,
        'Common.sql 中 secret_key 默认值应保持为空字符串'
    );

    echo "cron_web_secret_key_test passed\n";
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    if ($originalScriptFilename === null) {
        unset($_SERVER['SCRIPT_FILENAME']);
    } else {
        $_SERVER['SCRIPT_FILENAME'] = $originalScriptFilename;
    }
    $app->setRuntimePath($originalRuntimePath);
    if (is_array($originalDbConfig)) {
        Config::set($originalDbConfig, 'database');
    }
    if (is_array($originalCacheConfig)) {
        Config::set($originalCacheConfig, 'cache');
    }
    restore_error_handler();
    if (is_dir($tempRoot)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($tempRoot);
    }
}
