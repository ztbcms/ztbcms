<?php

use app\common\controller\cron\Dashboard;
use app\common\cronscript\CronScript;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronModel;
use app\common\model\cron\CronSchedulingLogModel;
use app\common\service\cron\CronService;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

/**
 * 返回 createReturn(false, ...) 的失败脚本
 */
class CronExplicitStatusFalseTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(false, ['cron_id' => $cronId, 'reason' => 'remote_timeout'], '业务校验失败');
    }
}

/**
 * 返回 ['status' => 0] 的失败脚本
 */
class CronExplicitStatusZeroTask extends CronScript
{
    public function run($cronId): array
    {
        return ['status' => 0, 'msg' => 'status为0'];
    }
}

/**
 * 直接返回 bool false 的失败脚本
 */
class CronExplicitBoolFalseTask extends CronScript
{
    public function run($cronId)
    {
        return false;
    }
}

/**
 * 兼容旧版仅返回统计数组（不含 status 键）的脚本
 */
class CronLegacyStatsArrayTask extends CronScript
{
    public function run($cronId): array
    {
        return ['total' => 5, 'success' => 3, 'error' => 2];
    }
}

/**
 * 兼容旧版仅返回全零统计数组的脚本
 */
class CronLegacyEmptyStatsArrayTask extends CronScript
{
    public function run($cronId): array
    {
        return ['total' => 0, 'success' => 0, 'error' => 0];
    }
}

/**
 * 返回 createReturn(true, ...) 的成功脚本
 */
class CronExplicitStatusTrueTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(true, ['ok' => 1], '执行成功');
    }
}

/**
 * 无返回值（null）的兼容脚本
 */
class CronNullReturnTask extends CronScript
{
    public function run($cronId)
    {
        return null;
    }
}

/**
 * 返回标量 0 的兼容脚本
 */
class CronScalarZeroReturnTask extends CronScript
{
    public function run($cronId)
    {
        return 0;
    }
}

/**
 * 抛出 RuntimeException 的脚本
 */
class CronExceptionTask extends CronScript
{
    public function run($cronId)
    {
        throw new RuntimeException('boom_exception');
    }
}

/**
 * 抛出 Error 的脚本
 */
class CronPhpErrorTask extends CronScript
{
    public function run($cronId)
    {
        throw new TypeError('boom_type_error');
    }
}

/**
 * 返回超长失败结构（超出 MySQL TEXT 65535 字节）的脚本
 */
class CronOversizedFailureTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(
            false,
            ['cron_id' => $cronId, 'blob' => str_repeat('D', 80000)],
            '超长失败前缀_' . str_repeat('中', 30000)
        );
    }
}

/**
 * 返回包含非法 UTF-8 字节的失败脚本
 */
class CronInvalidUtf8FailureTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(false, ['cron_id' => $cronId], "中文失败\xFF\xFE详情");
    }
}

/**
 * 返回超长字符串 code（70000 字节）搭配短中文 msg 的失败脚本
 */
class CronOversizedCodeFailureTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(false, ['cron_id' => $cronId], '中文原因_短消息', str_repeat('E', 70000));
    }
}

/**
 * 返回接近上限字符串 code（65480 字节）搭配短中文 msg 的失败脚本
 */
class CronNearLimitCodeFailureTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(false, ['cron_id' => $cronId], '中文原因_边界短消息', str_repeat('B', 65480));
    }
}

/**
 * 返回包含四字节 emoji 字符的失败结构脚本
 */
class CronEmojiFailureTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(false, ['cron_id' => $cronId], 'emoji失败_🧪_详情');
    }
}

/**
 * 抛出包含四字节 emoji 字符异常的脚本
 */
class CronEmojiThrowTask extends CronScript
{
    public function run($cronId)
    {
        throw new RuntimeException('emoji异常_🧪_' . str_repeat('x', 70000));
    }
}

/**
 * 校验原始日志文本或其 JSON 解码后的 msg 字段是否包含指定子串
 *
 * @param string $rawMsg         原始 result_msg
 * @param string $expectedSubstr 期望子串
 * @return bool
 */
function containsExpectedResultText(string $rawMsg, string $expectedSubstr): bool
{
    if (strpos($rawMsg, $expectedSubstr) !== false) {
        return true;
    }
    $decoded = json_decode($rawMsg, true);
    return is_array($decoded)
        && isset($decoded['msg'])
        && is_scalar($decoded['msg'])
        && strpos((string) $decoded['msg'], $expectedSubstr) !== false;
}

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertExplicitFailure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$app = null;
$originalDbConfig = null;
$originalCacheConfig = null;
$originalRuntimePath = null;
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_explicit_fail_test_' . uniqid('', true);
$tempRuntimeDir = $tempRoot . '/runtime';
$tempCacheDir = $tempRoot . '/cache';
$exitCode = 0;

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

try {
    if (!mkdir($tempRuntimeDir, 0777, true) && !is_dir($tempRuntimeDir)) {
        throw new RuntimeException('无法创建临时 runtime 目录');
    }
    if (!mkdir($tempCacheDir, 0777, true) && !is_dir($tempCacheDir)) {
        throw new RuntimeException('无法创建临时缓存目录');
    }

    $app = new App(dirname(__DIR__));
    $app->initialize();
    $originalDbConfig = Config::get('database');
    $originalCacheConfig = Config::get('cache');
    $originalRuntimePath = $app->getRuntimePath();
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);

    Config::set([
        'default' => 'cron_explicit_fail_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_explicit_fail_test' => [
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
        key VARCHAR(32) NOT NULL DEFAULT "",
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
        result_msg TEXT CHECK (length(CAST(result_msg AS BLOB)) <= 65535)
    )');

    Db::name('cron_config')->insertAll([
        ['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => (string) CronConfigModel::ENABLE_YES, 'title' => '是否启用', 'descrption' => ''],
        ['key' => CronConfigModel::KEY_ENABLE_SECRET_KEY, 'value' => 'fail_test_secret', 'title' => '私钥', 'descrption' => ''],
    ]);

    $dashboardRef = new ReflectionClass(Dashboard::class);
    /** @var Dashboard $dashboard */
    $dashboard = $dashboardRef->newInstanceWithoutConstructor();

    $runManual = function (int $cronId) use ($app, $dashboard): array {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
        $req->setMethod('POST');
        $req->withPost([
            '_action' => 'runAction',
            'cron_id' => $cronId,
        ]);
        $app->instance('request', $req);
        return $dashboard->cron($req);
    };

    $seedCron = function (string $className, bool $due = true): int {
        $now = time();
        return (int) Db::name('cron')->insertGetId([
            'type' => 0,
            'subject' => $className,
            'loop_type' => 'now',
            'loop_daytime' => '0-0-5',
            'cron_file' => $className,
            'isopen' => CronModel::OPEN_STATUS_ON,
            'created_time' => $now - 100,
            'modified_time' => 0,
            'next_time' => $due ? ($now - 60) : ($now + 3600),
            'data' => '',
        ]);
    };

    // 1. 显式返回失败（createReturn(false, ...) / ['status' => 0] / false）与异常处理：手动执行失败 + 日志失败 + 调度 error_count +1
    $failureClasses = [
        [CronExplicitStatusFalseTask::class, '业务校验失败'],
        [CronExplicitStatusZeroTask::class, 'status为0'],
        [CronExplicitBoolFalseTask::class, '执行失败'],
        [CronExceptionTask::class, 'boom_exception'],
        [CronPhpErrorTask::class, 'boom_type_error'],
    ];

    foreach ($failureClasses as [$cls, $expectedMsgSubstr]) {
        Db::execute('DELETE FROM cron');
        Db::execute('DELETE FROM cron_log');
        Db::execute('DELETE FROM cron_scheduling_log');

        $id = $seedCron($cls, true);

        // 手动执行验证
        $manualRes = $runManual($id);
        assertExplicitFailure(
            ($manualRes['status'] ?? true) === false && ($manualRes['msg'] ?? '') === '执行失败',
            $cls . ' 手动执行应返回失败，实际: ' . json_encode($manualRes, JSON_UNESCAPED_UNICODE)
        );
        $manualLog = CronLogModel::where('cron_id', $id)->order('id', 'DESC')->find();
        assertExplicitFailure(
            $manualLog && (int) $manualLog->result === CronLogModel::RESULT_FAIL
            && containsExpectedResultText((string) $manualLog->result_msg, $expectedMsgSubstr),
            $cls . ' 手动执行日志应记为 FAIL 且保留错误信息'
        );
        $manualLogId = (int) $manualLog->id;

        // 调度器执行验证（error_amount = 1, cron_scheduling_log.error_count = 1）
        $schedRes = CronService::runScheduler([]);
        assertExplicitFailure(
            ($schedRes['data']['total_amount'] ?? -1) === 1
            && ($schedRes['data']['error_amount'] ?? -1) === 1,
            $cls . ' 调度器 error_amount 必须为 1，实际: ' . json_encode($schedRes, JSON_UNESCAPED_UNICODE)
        );
        $schedLog = CronSchedulingLogModel::order('id', 'DESC')->find();
        assertExplicitFailure(
            $schedLog && (int) $schedLog->error_count === 1 && (int) $schedLog->cron_count === 1,
            $cls . ' 调度汇总日志 error_count 必须为 1'
        );
        $cronLogLatest = CronLogModel::where('cron_id', $id)->order('id', 'DESC')->find();
        assertExplicitFailure(
            $cronLogLatest && (int) $cronLogLatest->id > $manualLogId
            && (int) $cronLogLatest->result === CronLogModel::RESULT_FAIL
            && containsExpectedResultText((string) $cronLogLatest->result_msg, $expectedMsgSubstr),
            $cls . ' 调度后最新任务日志应为新写入记录且记为 FAIL'
        );

        if ($cls === CronExplicitStatusFalseTask::class) {
            foreach (['手动日志' => $manualLog, '调度日志' => $cronLogLatest] as $tag => $logRow) {
                $decoded = json_decode((string) $logRow->result_msg, true);
                assertExplicitFailure(
                    is_array($decoded)
                    && ($decoded['status'] ?? null) === false
                    && ($decoded['code'] ?? null) === 400
                    && ($decoded['data']['cron_id'] ?? null) === $id
                    && ($decoded['data']['reason'] ?? null) === 'remote_timeout'
                    && ($decoded['msg'] ?? null) === '业务校验失败',
                    $cls . ' ' . $tag . ' JSON 结构不完整: ' . (string) $logRow->result_msg
                );
            }
        }
    }

    // 1.1 超长失败正文（>65535 字节）不应阻断本轮调度与后续任务执行，且应保留核心失败字段和截断标记
    Db::execute('DELETE FROM cron');
    Db::execute('DELETE FROM cron_log');
    Db::execute('DELETE FROM cron_scheduling_log');

    $oversizedId = $seedCron(CronOversizedFailureTask::class, true);
    $followOkId = $seedCron(CronExplicitStatusTrueTask::class, true);
    $manualOverRes = $runManual($oversizedId);
    assertExplicitFailure(
        ($manualOverRes['status'] ?? true) === false && ($manualOverRes['msg'] ?? '') === '执行失败',
        '超长失败结构手动执行应返回失败而非执行异常: ' . json_encode($manualOverRes, JSON_UNESCAPED_UNICODE)
    );
    $manualOverLog = CronLogModel::where('cron_id', $oversizedId)->order('id', 'DESC')->find();
    assertExplicitFailure(
        $manualOverLog && (int) $manualOverLog->result === CronLogModel::RESULT_FAIL
        && strlen((string) $manualOverLog->result_msg) <= CronModel::MAX_RESULT_MSG_BYTES,
        '超长失败日志必须安全裁剪至 TEXT 上限内'
    );
    $manualOverLogId = (int) $manualOverLog->id;
    $overDecoded = json_decode((string) $manualOverLog->result_msg, true);
    assertExplicitFailure(
        is_array($overDecoded)
        && ($overDecoded['status'] ?? null) === false
        && ($overDecoded['code'] ?? null) === 400
        && ($overDecoded['truncated'] ?? false) === true
        && strpos((string) ($overDecoded['msg'] ?? ''), '超长失败前缀_') === 0,
        '超长失败日志应保留 status/code/truncated 与前缀 msg'
    );

    $overSchedRes = CronService::runScheduler([]);
    assertExplicitFailure(
        ($overSchedRes['data']['total_amount'] ?? -1) === 2
        && ($overSchedRes['data']['error_amount'] ?? -1) === 1,
        '同轮包含超长失败与正常任务时，应继续执行全部任务且 error_amount=1: ' . json_encode($overSchedRes, JSON_UNESCAPED_UNICODE)
    );
    $overSchedSummary = CronSchedulingLogModel::order('id', 'DESC')->find();
    assertExplicitFailure(
        $overSchedSummary && (int) $overSchedSummary->error_count === 1 && (int) $overSchedSummary->cron_count === 2,
        '超长失败同轮调度的持久化汇总 error_count 必须为 1 且 cron_count 为 2'
    );
    $schedOverLog = CronLogModel::where('cron_id', $oversizedId)->order('id', 'DESC')->find();
    $schedOverDecoded = $schedOverLog ? json_decode((string) $schedOverLog->result_msg, true) : null;
    assertExplicitFailure(
        $schedOverLog && (int) $schedOverLog->id > $manualOverLogId
        && (int) $schedOverLog->result === CronLogModel::RESULT_FAIL
        && strlen((string) $schedOverLog->result_msg) <= CronModel::MAX_RESULT_MSG_BYTES
        && is_array($schedOverDecoded)
        && ($schedOverDecoded['status'] ?? null) === false
        && ($schedOverDecoded['code'] ?? null) === 400
        && ($schedOverDecoded['truncated'] ?? false) === true,
        '调度为超长失败任务新写入的日志必须可解析且不超过 65535 字节'
    );
    $followLog = CronLogModel::where('cron_id', $followOkId)->order('id', 'DESC')->find();
    assertExplicitFailure(
        $followLog && (int) $followLog->result === CronLogModel::RESULT_SUCCESS,
        '同轮后续正常任务应成功执行并写入日志'
    );

    // 1.1.1 超长 code（70000 字节）与接近上限 code（65480 字节）均应输出有效 JSON 并完整保留可读 msg
    foreach ([
        [CronOversizedCodeFailureTask::class, '中文原因_短消息'],
        [CronNearLimitCodeFailureTask::class, '中文原因_边界短消息'],
    ] as [$codeCls, $expectedShortMsg]) {
        Db::execute('DELETE FROM cron');
        Db::execute('DELETE FROM cron_log');
        Db::execute('DELETE FROM cron_scheduling_log');

        $codeTaskId = $seedCron($codeCls, true);
        $codeManualRes = $runManual($codeTaskId);
        assertExplicitFailure(($codeManualRes['status'] ?? true) === false, $codeCls . ' 手动执行应失败');
        $codeManualLog = CronLogModel::where('cron_id', $codeTaskId)->order('id', 'DESC')->find();
        $codeManualLogId = $codeManualLog ? (int) $codeManualLog->id : 0;

        $codeSchedRes = CronService::runScheduler([]);
        assertExplicitFailure(
            ($codeSchedRes['data']['error_amount'] ?? -1) === 1,
            $codeCls . ' 调度 error_amount 必须为 1'
        );
        $codeSchedLog = CronLogModel::where('cron_id', $codeTaskId)->order('id', 'DESC')->find();
        assertExplicitFailure(
            $codeSchedLog && (int) $codeSchedLog->id > $codeManualLogId
            && (int) $codeSchedLog->result === CronLogModel::RESULT_FAIL
            && strlen((string) $codeSchedLog->result_msg) <= CronModel::MAX_RESULT_MSG_BYTES,
            $codeCls . ' 调度新写入日志应标记 FAIL 且字节数不越界'
        );
        $codeDecoded = json_decode((string) $codeSchedLog->result_msg, true);
        assertExplicitFailure(
            is_array($codeDecoded)
            && ($codeDecoded['status'] ?? null) === false
            && ($codeDecoded['truncated'] ?? false) === true
            && ($codeDecoded['msg'] ?? null) === $expectedShortMsg,
            $codeCls . ' 必须输出有效 JSON 且完整保留短 msg，实际: ' . (string) $codeSchedLog->result_msg
        );
    }

    // 1.2 无效 UTF-8 字节不得使 msg 丢失为 null，仍应记失败并增加调度错误数
    Db::execute('DELETE FROM cron');
    Db::execute('DELETE FROM cron_log');
    Db::execute('DELETE FROM cron_scheduling_log');
    $invalidUtf8Id = $seedCron(CronInvalidUtf8FailureTask::class, true);
    $utf8SchedRes = CronService::runScheduler([]);
    assertExplicitFailure(
        ($utf8SchedRes['data']['total_amount'] ?? -1) === 1
        && ($utf8SchedRes['data']['error_amount'] ?? -1) === 1,
        '无效 UTF-8 失败任务调度 error_amount 必须为 1'
    );
    $utf8Log = CronLogModel::where('cron_id', $invalidUtf8Id)->order('id', 'DESC')->find();
    $utf8Decoded = $utf8Log ? json_decode((string) $utf8Log->result_msg, true) : null;
    assertExplicitFailure(
        $utf8Log && (int) $utf8Log->result === CronLogModel::RESULT_FAIL
        && is_array($utf8Decoded)
        && ($utf8Decoded['status'] ?? null) === false
        && strpos((string) ($utf8Decoded['msg'] ?? ''), '中文失败') !== false
        && strpos((string) ($utf8Decoded['msg'] ?? ''), '详情') !== false,
        '无效 UTF-8 失败消息不得丢失为 null，实际: ' . ($utf8Log ? (string) $utf8Log->result_msg : 'null')
    );

    // 1.3 四字节 emoji 在结构化日志（ASCII 转义）与异常文本日志（替换四字节字符）中均兼容传统 utf8 字符集
    Db::execute('DELETE FROM cron');
    Db::execute('DELETE FROM cron_log');
    Db::execute('DELETE FROM cron_scheduling_log');
    $emojiFailId = $seedCron(CronEmojiFailureTask::class, true);
    $emojiThrowId = $seedCron(CronEmojiThrowTask::class, true);
    $emojiSchedRes = CronService::runScheduler([]);
    assertExplicitFailure(
        ($emojiSchedRes['data']['total_amount'] ?? -1) === 2
        && ($emojiSchedRes['data']['error_amount'] ?? -1) === 2,
        '含四字节 emoji 的失败与异常任务调度 error_amount 必须为 2'
    );
    $emojiFailLog = CronLogModel::where('cron_id', $emojiFailId)->order('id', 'DESC')->find();
    $emojiFailMsg = $emojiFailLog ? (string) $emojiFailLog->result_msg : '';
    $emojiFailDecoded = json_decode($emojiFailMsg, true);
    assertExplicitFailure(
        $emojiFailLog && (int) $emojiFailLog->result === CronLogModel::RESULT_FAIL
        && strlen($emojiFailMsg) <= CronModel::MAX_RESULT_MSG_BYTES
        && preg_match('/[\x{10000}-\x{10FFFF}]/u', $emojiFailMsg) === 0
        && is_array($emojiFailDecoded)
        && ($emojiFailDecoded['status'] ?? null) === false
        && ($emojiFailDecoded['msg'] ?? '') === 'emoji失败_🧪_详情',
        '结构化 emoji 失败日志应使用 ASCII 转义、不含原始四字节字符且完整还原 msg'
    );
    $emojiThrowLog = CronLogModel::where('cron_id', $emojiThrowId)->order('id', 'DESC')->find();
    $emojiThrowMsg = $emojiThrowLog ? (string) $emojiThrowLog->result_msg : '';
    assertExplicitFailure(
        $emojiThrowLog && (int) $emojiThrowLog->result === CronLogModel::RESULT_FAIL
        && strlen($emojiThrowMsg) <= CronModel::MAX_RESULT_MSG_BYTES
        && preg_match('//u', $emojiThrowMsg) === 1
        && preg_match('/[\x{10000}-\x{10FFFF}]/u', $emojiThrowMsg) === 0
        && strpos($emojiThrowMsg, 'emoji异常_') === 0,
        '异常 emoji 失败日志必须清理四字节字符并保持合法 UTF-8'
    );

    // 2. 向后兼容（统计数组不含 status 键、createReturn(true)、null、标量 0）：手动执行成功 + 日志成功 + 调度 error_count = 0
    $successClasses = [
        [CronLegacyStatsArrayTask::class, '"error":2'],
        [CronLegacyEmptyStatsArrayTask::class, '"total":0'],
        [CronExplicitStatusTrueTask::class, '执行成功'],
        [CronNullReturnTask::class, '未返回结果'],
        [CronScalarZeroReturnTask::class, '0'],
    ];

    foreach ($successClasses as [$cls, $expectedMsgSubstr]) {
        Db::execute('DELETE FROM cron');
        Db::execute('DELETE FROM cron_log');
        Db::execute('DELETE FROM cron_scheduling_log');

        $id = $seedCron($cls, true);

        $manualRes = $runManual($id);
        assertExplicitFailure(
            ($manualRes['status'] ?? false) === true && ($manualRes['msg'] ?? '') === '执行成功',
            $cls . ' 手动执行应兼容成功，实际: ' . json_encode($manualRes, JSON_UNESCAPED_UNICODE)
        );
        $manualLog = CronLogModel::where('cron_id', $id)->order('id', 'DESC')->find();
        assertExplicitFailure(
            $manualLog && (int) $manualLog->result === CronLogModel::RESULT_SUCCESS
            && containsExpectedResultText((string) $manualLog->result_msg, $expectedMsgSubstr),
            $cls . ' 日志应记为 SUCCESS 且保留正文，实际: ' . ($manualLog ? $manualLog->result_msg : 'null')
        );

        $schedRes = CronService::runScheduler([]);
        assertExplicitFailure(
            ($schedRes['data']['total_amount'] ?? -1) === 1
            && ($schedRes['data']['error_amount'] ?? -1) === 0,
            $cls . ' 调度器 error_amount 必须为 0，实际: ' . json_encode($schedRes, JSON_UNESCAPED_UNICODE)
        );
        $schedLog = CronSchedulingLogModel::order('id', 'DESC')->find();
        assertExplicitFailure(
            $schedLog && (int) $schedLog->error_count === 0,
            $cls . ' 调度汇总日志 error_count 必须为 0'
        );
    }

    echo "cron_explicit_failure_result_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    if ($app !== null && $originalRuntimePath !== null) {
        $app->setRuntimePath($originalRuntimePath);
    }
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
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($tempRoot);
    }
}

if ($exitCode !== 0) {
    exit($exitCode);
}
