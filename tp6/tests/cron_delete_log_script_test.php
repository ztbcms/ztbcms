<?php

use app\common\cronscript\DeleteCronLogScript;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronSchedulingLogModel;
use Psr\Log\NullLogger;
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
function assertCronDeleteLog(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$exitCode = 0;
$origEnv = getenv('CRON_DELETE_LOG_DAYS');

try {
    putenv('CRON_DELETE_LOG_DAYS');
    $app = new App(dirname(__DIR__));
    $app->initialize();
    Config::set(['close' => true], 'log');
    Db::setLog(new NullLogger());

    // 1. 验证全局 tp6/config/cron.php 自动加载且原无效死配置已移除
    assertCronDeleteLog(
        !is_file(dirname(__DIR__) . '/app/common/config/cron.php'),
        '无效的多应用死配置 tp6/app/common/config/cron.php 应已移除'
    );
    assertCronDeleteLog(
        Config::has('cron.delete_log_days') && Config::get('cron.delete_log_days') === 30,
        '全局 config/cron.php 应自动加载且默认 delete_log_days=30'
    );

    // 2. 验证 config/cron.php 对环境变量正整数、非正整数、布尔值及非法值的处理
    $configFile = dirname(__DIR__) . '/config/cron.php';
    foreach ([
        ['val' => '7', 'expected' => 7],
        ['val' => '0', 'expected' => 1],
        ['val' => '-5', 'expected' => 1],
        ['val' => 'abc', 'expected' => 30],
        ['val' => '', 'expected' => 30],
        ['val' => true, 'expected' => 30],
        ['val' => false, 'expected' => 30],
        ['val' => 'true', 'expected' => 30],
        ['val' => 'on', 'expected' => 30],
    ] as $case) {
        $app->env->set('cron.delete_log_days', $case['val']);
        $cfg = require $configFile;
        assertCronDeleteLog(
            ($cfg['delete_log_days'] ?? null) === $case['expected'],
            sprintf('cron.delete_log_days=%s 预期=%d，实际=%s', var_export($case['val'], true), $case['expected'], var_export($cfg['delete_log_days'] ?? null, true))
        );
    }
    $app->env->set('cron.delete_log_days', 30);

    // 3. 配置内存 SQLite，构造存在大 ID 断层的 cron_log 与 cron_scheduling_log 测试数据
    Config::set([
        'default' => 'cron_del_test',
        'auto_timestamp' => false,
        'connections' => [
            'cron_del_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY,
        cron_id INTEGER NOT NULL,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        result INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        result_msg TEXT
    )');
    Db::execute('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        error_count INTEGER NOT NULL,
        cron_count INTEGER NOT NULL
    )');

    $now = time();
    $oldTs = strtotime(date('Y-m-d')) - 10 * 86400;
    $freshTs = strtotime(date('Y-m-d')) - 2 * 86400;

    foreach ([
        [1, 1, $oldTs],
        [2, 1, $freshTs],
        [5005, 1, $oldTs],
        [12000, 1, $oldTs],
        [15000, 1, $freshTs],
    ] as [$id, $cronId, $startTime]) {
        Db::name('cron_log')->insert([
            'id' => $id,
            'cron_id' => $cronId,
            'start_time' => $startTime,
            'end_time' => $startTime + 1,
            'result' => 1,
            'use_time' => 10,
            'result_msg' => 'ok',
        ]);
        Db::name('cron_scheduling_log')->insert([
            'id' => $id,
            'start_time' => $startTime,
            'end_time' => $startTime + 1,
            'use_time' => 10,
            'error_count' => 0,
            'cron_count' => 1,
        ]);
    }

    $script = new DeleteCronLogScript();
    $limitTime = strtotime(date('Y-m-d')) - 5 * 86400 - 1;

    // 4. 使用小批次 limit=2 跨 ID 断层清理
    $del1 = $script->deleteCronLog($limitTime, 2);
    $del2 = $script->deleteCronSchedulingLog($limitTime, 2);
    assertCronDeleteLog($del1 === 3, 'cron_log 应清理全部 3 条跨断层过期记录，实际: ' . $del1);
    assertCronDeleteLog($del2 === 3, 'cron_scheduling_log 应清理全部 3 条跨断层过期记录，实际: ' . $del2);

    $remainLogIds = CronLogModel::order('id', 'asc')->column('id');
    $remainSchedIds = CronSchedulingLogModel::order('id', 'asc')->column('id');
    assertCronDeleteLog($remainLogIds == [2, 15000], 'cron_log 应保留未过期记录 [2, 15000]，实际: ' . json_encode($remainLogIds));
    assertCronDeleteLog($remainSchedIds == [2, 15000], 'cron_scheduling_log 应保留未过期记录 [2, 15000]，实际: ' . json_encode($remainSchedIds));

    // 5. 全未过期与空表边界
    assertCronDeleteLog($script->deleteCronLog($limitTime, 2) === 0, '无过期记录时应返回 0');
    Db::name('cron_log')->delete(true);
    assertCronDeleteLog($script->deleteCronLog($limitTime, 2) === 0, '空表时应返回 0');

    // 6. 验证 run() 读取 Config::get('cron.delete_log_days')（设置为 1 天）
    Config::set(['delete_log_days' => 1], 'cron');
    Db::name('cron_log')->insert([
        'id' => 20001,
        'cron_id' => 1,
        'start_time' => $freshTs, // 2 天前，配置 1 天后应被删除
        'end_time' => $freshTs + 1,
        'result' => 1,
        'use_time' => 5,
        'result_msg' => 'ok',
    ]);
    $runRes = $script->run(1);
    assertCronDeleteLog(($runRes['status'] ?? false) === true, 'run() 应返回成功');
    assertCronDeleteLog(
        (int) ($runRes['data']['delete_cron_log_amount'] ?? 0) === 1
        && (int) ($runRes['data']['delete_cron_scheduling_log_amount'] ?? 0) === 2,
        'run() 应按 cron.delete_log_days=1 清理 2 天前的记录（cron_log=1, cron_scheduling_log=[2,15000]共2条），实际: ' . json_encode($runRes)
    );

    // 7. 验证非法配置值（含布尔值 true）在 resolveDeleteLogDays() 回退 30
    Config::set(['delete_log_days' => 'invalid'], 'cron');
    $resolveMethod = new ReflectionMethod(DeleteCronLogScript::class, 'resolveDeleteLogDays');
    $resolveMethod->setAccessible(true);
    assertCronDeleteLog($resolveMethod->invoke($script) === 30, '非法 delete_log_days 应回退 30');
    Config::set(['delete_log_days' => true], 'cron');
    assertCronDeleteLog($resolveMethod->invoke($script) === 30, '布尔值 true 应回退 30 而非缩短至 1 天');
    Config::set(['delete_log_days' => 0], 'cron');
    assertCronDeleteLog($resolveMethod->invoke($script) === 1, '0 天应约束为 1 天');

    echo "cron_delete_log_script_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if ($origEnv === false) {
        putenv('CRON_DELETE_LOG_DAYS');
    } else {
        putenv('CRON_DELETE_LOG_DAYS=' . $origEnv);
    }
}

exit($exitCode);
