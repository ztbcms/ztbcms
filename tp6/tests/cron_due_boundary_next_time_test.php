<?php

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Db\Adapter\SQLiteAdapter;
use Phinx\Db\Adapter\TablePrefixAdapter;
use app\common\cronscript\CronScript;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronModel;
use app\common\service\cron\CronService;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

/**
 * 到点调度与下次执行时间推进测试任务
 */
class CronDueBoundaryTestTask extends CronScript
{
    /**
     * @var int 任务执行次数
     */
    public static int $executedCount = 0;

    /**
     * 执行任务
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

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertCronDueBoundary(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$originalTz = date_default_timezone_get();
$app = null;
$originalDbConfig = null;
$originalCacheConfig = null;
$originalRuntimePath = null;

$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_due_boundary_test_' . uniqid('', true);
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
    date_default_timezone_set('Asia/Shanghai');

    // 1. 直接验证 CronModel::getNextTime() 对 hour 与全周期的严格未来时间语义
    $hourCases = [
        ['10:15:01 过点 1 秒应推至 11:15:00', '2026-01-31 10:15:01', 15, '2026-01-31 11:15:00'],
        ['10:15:00 整点触发应推至 11:15:00', '2026-01-31 10:15:00', 15, '2026-01-31 11:15:00'],
        ['10:14:59 提前 1 秒应保持本小时 10:15:00', '2026-01-31 10:14:59', 15, '2026-01-31 10:15:00'],
        ['23:15:01 跨日应推至次日 00:15:00', '2026-01-31 23:15:01', 15, '2026-02-01 00:15:00'],
        ['00:00:00 整点每小时 00 分应推至 01:00:00', '2026-01-31 00:00:00', 0, '2026-01-31 01:00:00'],
    ];
    foreach ($hourCases as [$label, $nowStr, $minute, $expectedStr]) {
        $nowTs = strtotime($nowStr);
        $expectedTs = strtotime($expectedStr);
        $actualTs = CronModel::getNextTime('hour', 0, 0, $minute, $nowTs);
        assertCronDueBoundary(
            $actualTs === $expectedTs && $actualTs > $nowTs,
            sprintf('%s 失败：预期 %s，实际 %s', $label, $expectedStr, date('Y-m-d H:i:s', $actualTs))
        );
    }

    // 校验 5 种循环类型在到达/越过执行点前后均严格 > $now
    $allLoopTypesCases = [
        ['month', 15, 9, 0, strtotime('2026-01-15 09:00:00')],
        ['week', 4, 9, 0, strtotime('2026-01-15 09:00:00')], // 2026-01-15 为周四(4)
        ['day', 0, 9, 0, strtotime('2026-01-15 09:00:00')],
        ['hour', 0, 0, 15, strtotime('2026-01-15 10:15:00')],
        ['now', 0, 0, 5, strtotime('2026-01-15 10:15:00')],
        ['now', 0, 0, 0, strtotime('2026-01-15 10:15:30')],
    ];
    foreach ($allLoopTypesCases as [$type, $d, $h, $m, $anchorTs]) {
        foreach ([$anchorTs - 1, $anchorTs, $anchorTs + 1] as $clock) {
            $nextTs = CronModel::getNextTime($type, $d, $h, $m, $clock);
            assertCronDueBoundary(
                $nextTs > $clock,
                sprintf('loop_type=%s 在 clock=%s 下返回的 next_time=%s 必须严格晚于当前时间', $type, date('Y-m-d H:i:s', $clock), date('Y-m-d H:i:s', $nextTs))
            );
        }
    }

    // 校验夏令时回拨时区（Pacific/Chatham 与 America/Santiago）下 hour 与 now 严格 > $now 且不倒退
    date_default_timezone_set('Pacific/Chatham');
    $chathamBase = strtotime('2026-04-05 02:45:01 +12:45');
    $chathamNext = CronModel::getNextTime('hour', 0, 0, 15, $chathamBase);
    assertCronDueBoundary(
        $chathamNext > $chathamBase && (int) date('i', $chathamNext) === 15,
        'Pacific/Chatham 夏令时回拨下 hour 返回值必须严格大于基准时间且命中 15 分，实际 diff=' . ($chathamNext - $chathamBase)
    );

    date_default_timezone_set('America/Santiago');
    foreach (['2026-04-04 23:59:30 -03:00', '2026-04-04 23:00:30 -04:00'] as $santiagoStr) {
        $santiagoBase = strtotime($santiagoStr);
        $santiagoNext = CronModel::getNextTime('now', 0, 0, 1, $santiagoBase);
        assertCronDueBoundary(
            $santiagoNext === ($santiagoBase + 30) && $santiagoNext > $santiagoBase,
            'America/Santiago 夏令时回拨（' . $santiagoStr . '）下 now 1 分钟间隔必须严格递增，实际 diff=' . ($santiagoNext - $santiagoBase)
        );
    }
    date_default_timezone_set('Asia/Shanghai');

    // 校验 week/day/hour/now 在 getLoopData 中拒绝非法字符、尾随换行与 INT UNSIGNED 溢出，保留合法最大值与字符串
    assertCronDueBoundary(CronModel::getLoopData('hour', ['hour_minute' => '15']) !== false, '合法 hour 字符串应通过');
    assertCronDueBoundary(CronModel::getLoopData('hour', ['hour_minute' => 'fifteen']) === false, '非法 hour 字符串应被拒绝');
    assertCronDueBoundary(CronModel::getLoopData('hour', ['hour_minute' => "15\n"]) === false, '带尾随换行符 hour 应被拒绝');
    assertCronDueBoundary(CronModel::getLoopData('hour', ['hour_minute' => 60]) === false, '越界 hour_minute=60 应被拒绝');
    assertCronDueBoundary(CronModel::getLoopData('day', ['day_hour' => '24']) === false, '越界 day_hour=24 应被拒绝');
    assertCronDueBoundary(CronModel::getLoopData('week', ['week_day' => 7, 'week_hour' => 9]) === false, '越界 week_day=7 应被拒绝');
    assertCronDueBoundary(CronModel::getLoopData('now', ['now_time' => 0, 'now_type' => 'minute']) === false, 'now_time=0 应被拒绝');
    assertCronDueBoundary(CronModel::getLoopData('now', ['now_time' => 5, 'now_type' => 'second']) === false, '非法 now_type 应被拒绝');

    $nowFloorMinute = time() - ((int) date('s'));
    $maxValidDays = intdiv(CronModel::MAX_NEXT_TIME - $nowFloorMinute, 86400);
    $maxDaysRes = CronModel::getLoopData('now', ['now_time' => (string) $maxValidDays, 'now_type' => 'day']);
    assertCronDueBoundary(
        is_array($maxDaysRes) && $maxDaysRes[0] <= CronModel::MAX_NEXT_TIME && $maxDaysRes[1] === $maxValidDays . '-0-0',
        '最大合法 INT UNSIGNED 天数间隔应通过并保证 next_time 不越界'
    );
    assertCronDueBoundary(
        CronModel::getLoopData('now', ['now_time' => $maxValidDays + 1, 'now_type' => 'day']) === false,
        '超出最大合法天数 1 天应被拒绝'
    );
    assertCronDueBoundary(
        CronModel::getLoopData('now', ['now_time' => 48000, 'now_type' => 'day']) === false,
        '48000 天导致 INT UNSIGNED 溢出应被拒绝'
    );
    assertCronDueBoundary(
        CronModel::getLoopData('now', ['now_time' => '99999999999999999999', 'now_type' => 'minute']) === false,
        '超长数字字符串应被拒绝'
    );

    // 1.5 验证安装 SQL 与日志表时间戳无符号迁移
    $commonSql = file_get_contents(dirname(__DIR__) . '/app/common/install/Common.sql');
    assertCronDueBoundary(
        is_string($commonSql)
        && preg_match('/CREATE TABLE `cms_cron_log`.*?`start_time`\s+int\(10\)\s+unsigned\s+NOT NULL.*?`end_time`\s+int\(10\)\s+unsigned\s+NOT NULL/is', $commonSql) === 1
        && preg_match('/CREATE TABLE `cms_cron_scheduling_log`.*?`start_time`\s+int\(10\)\s+unsigned\s+NOT NULL.*?`end_time`\s+int\(10\)\s+unsigned\s+NOT NULL/is', $commonSql) === 1,
        'Common.sql 中 cron_log 与 cron_scheduling_log 的 start_time/end_time 必须均为 int(10) unsigned NOT NULL'
    );

    $migFile = dirname(__DIR__) . '/database/migrations/20261203000500_widen_cron_log_timestamps_unsigned.php';
    assertCronDueBoundary(is_file($migFile), '缺少时间戳无符号调整迁移文件');
    require_once $migFile;

    $mysqlSpy = new class(['name' => 'test_db', 'table_prefix' => 'cms_']) extends MysqlAdapter {
        public array $executedSql = [];

        public function __construct(array $options)
        {
            parent::__construct($options);
            $this->setConnection(new PDO('sqlite::memory:'));
        }

        public function connect(): void
        {
        }

        public function hasTable(string $tableName): bool
        {
            return in_array($tableName, ['cms_cron_log', 'cms_cron_scheduling_log'], true);
        }

        public function hasColumn(string $tableName, string $columnName): bool
        {
            return $this->hasTable($tableName) && in_array($columnName, ['start_time', 'end_time'], true);
        }

        public function getAttribute(int $attribute)
        {
            return $attribute === PDO::ATTR_SERVER_VERSION ? '8.0.0' : parent::getAttribute($attribute);
        }

        public function execute(string $sql, array $params = []): int
        {
            $this->executedSql[] = $sql;
            return 1;
        }
    };
    $prefixedMysql = new TablePrefixAdapter($mysqlSpy);
    $tsMig = new WidenCronLogTimestampsUnsigned('test', 20261203000500);
    $tsMig->setAdapter($prefixedMysql);
    $tsMig->up();
    $tsMig->down();

    $alterSqls = array_values(array_filter(
        $mysqlSpy->executedSql,
        static fn (string $sql): bool => strpos($sql, 'ALTER TABLE `cms_cron_') === 0
    ));
    assertCronDueBoundary(
        count($alterSqls) === 4
        && strpos($alterSqls[0], 'ALTER TABLE `cms_cron_log`') === 0
        && strpos($alterSqls[0], 'INT(10) unsigned NOT NULL') !== false
        && strpos($alterSqls[1], 'ALTER TABLE `cms_cron_scheduling_log`') === 0
        && strpos($alterSqls[1], 'INT(10) unsigned NOT NULL') !== false
        && strpos($alterSqls[2], 'INT(11) NOT NULL') !== false
        && strpos($alterSqls[3], 'INT(11) NOT NULL') !== false,
        'WidenCronLogTimestampsUnsigned 生成的 Mysql DDL 不符合预期: ' . json_encode($alterSqls, JSON_UNESCAPED_UNICODE)
    );

    $sqliteAdapter = new SQLiteAdapter(['memory' => true, 'name' => 'sqlite_ts_mig_test', 'table_prefix' => 'cms_']);
    $prefixedSqlite = new TablePrefixAdapter($sqliteAdapter);
    $prefixedSqlite->execute('CREATE TABLE `cms_cron_log` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `cron_id` INTEGER NOT NULL, `start_time` INTEGER NOT NULL, `end_time` INTEGER NOT NULL, `result` INTEGER NOT NULL DEFAULT 1, `use_time` INTEGER NOT NULL DEFAULT 0, `result_msg` TEXT)');
    $prefixedSqlite->execute('CREATE TABLE `cms_cron_scheduling_log` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `start_time` INTEGER NOT NULL, `end_time` INTEGER NOT NULL, `use_time` INTEGER NOT NULL, `error_count` INTEGER NOT NULL, `cron_count` INTEGER NOT NULL)');
    $sqliteMig = new WidenCronLogTimestampsUnsigned('test', 20261203000500);
    $sqliteMig->setAdapter($prefixedSqlite);
    $sqliteMig->up();
    $sqliteMig->down();

    // 2. 初始化隔离临时运行环境与内存 SQLite，验证调度器整点匹配与不重跑
    if (!mkdir($tempRuntimeDir, 0777, true) && !is_dir($tempRuntimeDir)) {
        throw new RuntimeException('创建临时 runtime 目录失败');
    }
    if (!mkdir($tempCacheDir, 0777, true) && !is_dir($tempCacheDir)) {
        throw new RuntimeException('创建临时缓存目录失败');
    }

    $app = new App(dirname(__DIR__));
    $app->initialize();
    $originalDbConfig = Config::get('database');
    $originalCacheConfig = Config::get('cache');
    $originalRuntimePath = $app->getRuntimePath();
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);

    Config::set([
        'default' => 'cron_due_boundary_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_due_boundary_test' => [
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
        created_time INTEGER NOT NULL DEFAULT 0 CHECK (created_time BETWEEN 0 AND 4294967295),
        modified_time INTEGER NOT NULL DEFAULT 0 CHECK (modified_time BETWEEN 0 AND 4294967295),
        next_time INTEGER NOT NULL DEFAULT 0 CHECK (next_time BETWEEN 0 AND 4294967295),
        data TEXT
    )');
    Db::execute('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_time INTEGER NOT NULL CHECK (start_time BETWEEN 0 AND 4294967295),
        end_time INTEGER NOT NULL CHECK (end_time BETWEEN 0 AND 4294967295),
        use_time INTEGER NOT NULL,
        error_count INTEGER NOT NULL,
        cron_count INTEGER NOT NULL
    )');
    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0,
        start_time INTEGER NOT NULL DEFAULT 0 CHECK (start_time BETWEEN 0 AND 4294967295),
        end_time INTEGER NOT NULL DEFAULT 0 CHECK (end_time BETWEEN 0 AND 4294967295),
        result INTEGER NOT NULL DEFAULT 0,
        use_time INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT
    )');

    Db::name('cron_config')->insertAll([
        ['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => (string) CronConfigModel::ENABLE_YES, 'title' => '是否启用', 'descrption' => ''],
        ['key' => CronConfigModel::KEY_ENABLE_SECRET_KEY, 'value' => 'due_test_secret', 'title' => '私钥', 'descrption' => ''],
    ]);

    $firstDueTs = strtotime('2026-01-31 10:15:00');
    Db::name('cron')->insert([
        'cron_id' => 1,
        'type' => 0,
        'subject' => '每小时第15分钟任务',
        'loop_type' => 'hour',
        'loop_daytime' => '0-0-15',
        'cron_file' => CronDueBoundaryTestTask::class,
        'isopen' => CronModel::OPEN_STATUS_ON,
        'created_time' => $firstDueTs - 3600,
        'modified_time' => 0,
        'next_time' => $firstDueTs,
        'data' => '',
    ]);

    CronDueBoundaryTestTask::$executedCount = 0;

    // 10:14:59 提前 1 秒不应触发
    $resBefore = CronService::runScheduler(['now' => strtotime('2026-01-31 10:14:59')]);
    assertCronDueBoundary(($resBefore['data']['total_amount'] ?? -1) === 0 && CronDueBoundaryTestTask::$executedCount === 0, '10:14:59 不应提前触发任务');

    // 10:15:00 恰好到点应命中并推进到 11:15:00
    $resExact = CronService::runScheduler(['now' => strtotime('2026-01-31 10:15:00')]);
    assertCronDueBoundary(($resExact['data']['total_amount'] ?? -1) === 1 && CronDueBoundaryTestTask::$executedCount === 1, '10:15:00 整点必须命中并执行 1 次');
    $nextAfterFirst = (int) Db::name('cron')->where('cron_id', 1)->value('next_time');
    assertCronDueBoundary(
        $nextAfterFirst === strtotime('2026-01-31 11:15:00'),
        '10:15:00 执行后 next_time 应推进至 2026-01-31 11:15:00，实际: ' . date('Y-m-d H:i:s', $nextAfterFirst)
    );

    // 同一小时内（10:15:00 / 10:15:01 / 10:59:59）再次调度均不得重跑
    foreach (['2026-01-31 10:15:00', '2026-01-31 10:15:01', '2026-01-31 10:59:59'] as $sameHourStr) {
        $resAgain = CronService::runScheduler(['now' => strtotime($sameHourStr)]);
        assertCronDueBoundary(
            ($resAgain['data']['total_amount'] ?? -1) === 0 && CronDueBoundaryTestTask::$executedCount === 1,
            $sameHourStr . ' 同一小时再次调度不得重跑'
        );
    }

    // 11:15:00 下轮整点再次命中执行并推进至 12:15:00
    $resNextHour = CronService::runScheduler(['now' => strtotime('2026-01-31 11:15:00')]);
    assertCronDueBoundary(($resNextHour['data']['total_amount'] ?? -1) === 1 && CronDueBoundaryTestTask::$executedCount === 2, '11:15:00 整点应执行第 2 次');
    $nextAfterSecond = (int) Db::name('cron')->where('cron_id', 1)->value('next_time');
    assertCronDueBoundary(
        $nextAfterSecond === strtotime('2026-01-31 12:15:00'),
        '11:15:00 执行后 next_time 应推进至 2026-01-31 12:15:00，实际: ' . date('Y-m-d H:i:s', $nextAfterSecond)
    );

    // 2.2 独立场景：保留初始 next_time=10:15:00，首次在 10:15:01 调度，断言执行 1 次并推进至 11:15:00，同小时内不再重跑
    Db::name('cron')->where('cron_id', 1)->update([
        'next_time' => strtotime('2026-01-31 10:15:00'),
        'modified_time' => 0,
    ]);
    CronDueBoundaryTestTask::$executedCount = 0;
    $resDelayedFirst = CronService::runScheduler(['now' => strtotime('2026-01-31 10:15:01')]);
    assertCronDueBoundary(
        ($resDelayedFirst['data']['total_amount'] ?? -1) === 1 && CronDueBoundaryTestTask::$executedCount === 1,
        '初始 next_time=10:15:00 于 10:15:01 首次调度应执行 1 次'
    );
    $nextAfterDelayed = (int) Db::name('cron')->where('cron_id', 1)->value('next_time');
    assertCronDueBoundary(
        $nextAfterDelayed === strtotime('2026-01-31 11:15:00'),
        '10:15:01 首次调度后 next_time 应推进至 2026-01-31 11:15:00，实际: ' . date('Y-m-d H:i:s', $nextAfterDelayed)
    );
    foreach (['2026-01-31 10:16:00', '2026-01-31 10:59:59'] as $sameHourLater) {
        $resLater = CronService::runScheduler(['now' => strtotime($sameHourLater)]);
        assertCronDueBoundary(
            ($resLater['data']['total_amount'] ?? -1) === 0 && CronDueBoundaryTestTask::$executedCount === 1,
            $sameHourLater . ' 同小时再次调度不得重跑，累计执行次数应保持为 1'
        );
    }

    // 2.3 独立场景：已保存的合法长间隔任务（25000天）首次到期时再算会溢出 uint32，调度时必须执行该轮、安全持久化日志并继续执行同轮后续到期任务
    Db::name('cron')->where('cron_id', 1)->update(['isopen' => CronModel::OPEN_STATUS_OFF]);
    $longLoop = CronModel::getLoopData('now', ['now_time' => 25000, 'now_type' => 'day']);
    assertCronDueBoundary(is_array($longLoop) && $longLoop[0] <= CronModel::MAX_NEXT_TIME && $longLoop[0] > 2147483647, '25000天长间隔首次保存应合法且大于 2147483647');
    Db::name('cron')->insert([
        'cron_id' => 2,
        'type' => 0,
        'subject' => '长间隔边界任务',
        'loop_type' => 'now',
        'loop_daytime' => $longLoop[1],
        'cron_file' => CronDueBoundaryTestTask::class,
        'isopen' => CronModel::OPEN_STATUS_ON,
        'created_time' => time(),
        'modified_time' => 0,
        'next_time' => $longLoop[0],
        'data' => '',
    ]);
    Db::name('cron')->insert([
        'cron_id' => 3,
        'type' => 0,
        'subject' => '同轮后续常规任务',
        'loop_type' => 'hour',
        'loop_daytime' => '0-0-15',
        'cron_file' => CronDueBoundaryTestTask::class,
        'isopen' => CronModel::OPEN_STATUS_ON,
        'created_time' => time(),
        'modified_time' => 0,
        'next_time' => $longLoop[0] + 1,
        'data' => '',
    ]);
    CronDueBoundaryTestTask::$executedCount = 0;
    // 在 $longLoop[0] + 1 时调度，任务 2 和任务 3 均到期，验证两者的 cron_log 与 cron_scheduling_log 均超 2147483647 正常落库且整轮不中断
    $longScheduleNow = $longLoop[0] + 1;
    $resLongDue = CronService::runScheduler(['now' => $longScheduleNow]);
    assertCronDueBoundary(
        ($resLongDue['data']['total_amount'] ?? -1) === 2
        && ($resLongDue['data']['error_amount'] ?? -1) === 0
        && CronDueBoundaryTestTask::$executedCount === 2,
        '25000天长间隔到期时必须执行任务2且同轮继续执行任务3，实际: ' . json_encode($resLongDue, JSON_UNESCAPED_UNICODE)
    );
    $longTaskLog = Db::name('cron_log')->where('cron_id', 2)->order('id', 'DESC')->find();
    $longSchedLog = Db::name('cron_scheduling_log')->order('id', 'DESC')->find();
    assertCronDueBoundary(
        is_array($longTaskLog)
        && (int) $longTaskLog['start_time'] === $longScheduleNow
        && (int) $longTaskLog['end_time'] === $longScheduleNow
        && (int) $longTaskLog['start_time'] > 2147483647
        && is_array($longSchedLog)
        && (int) $longSchedLog['start_time'] === $longScheduleNow
        && (int) $longSchedLog['end_time'] === $longScheduleNow
        && (int) $longSchedLog['start_time'] > 2147483647
        && (int) $longSchedLog['cron_count'] === 2,
        '2038年后时间戳下 cron_log 与 cron_scheduling_log 必须均成功落库并保留真实无符号时间戳'
    );
    $longRow = Db::name('cron')->where('cron_id', 2)->find();
    assertCronDueBoundary(
        (int) ($longRow['next_time'] ?? 0) === CronModel::MAX_NEXT_TIME
        && (int) ($longRow['isopen'] ?? -1) === CronModel::OPEN_STATUS_OFF,
        '重算溢出 uint32 时应将 next_time 钳制到 MAX_NEXT_TIME 并关闭后续调度'
    );
    $resLongAgain = CronService::runScheduler(['now' => $longLoop[0] + 60]);
    assertCronDueBoundary(
        ($resLongAgain['data']['total_amount'] ?? -1) === 0 && CronDueBoundaryTestTask::$executedCount === 2,
        '溢出后关闭的任务在下一轮不得重复执行'
    );
    Db::name('cron')->whereIn('cron_id', [2, 3])->delete();
    Db::name('cron')->where('cron_id', 1)->update(['isopen' => CronModel::OPEN_STATUS_ON]);

    // 3. 验证不传入 now（默认实时 time()）时也能正常调度并把 next_time 推至未来
    CronDueBoundaryTestTask::$executedCount = 0;
    $realNow = time();
    Db::name('cron')->where('cron_id', 1)->update(['next_time' => $realNow]);
    $resRealtime = CronService::runScheduler([]);
    assertCronDueBoundary(
        ($resRealtime['data']['total_amount'] ?? -1) === 1 && CronDueBoundaryTestTask::$executedCount === 1,
        '不传 now 参数时到点任务应正常执行'
    );
    $nextRealtime = (int) Db::name('cron')->where('cron_id', 1)->value('next_time');
    assertCronDueBoundary($nextRealtime > $realNow, '实时调度后 next_time 必须严格晚于调度时刻');

    echo "cron_due_boundary_next_time_test passed\n";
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
    date_default_timezone_set($originalTz);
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
