<?php

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Db\Adapter\SQLiteAdapter;
use Phinx\Db\Adapter\TablePrefixAdapter;
use app\common\model\cron\CronLogModel;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertCronExecCmd(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 以数组参数安全执行隔离 CLI 命令并获取真实退出码与输出（兼容 PHP 7.4–8.3，带超时强杀）
 *
 * @param array $cmdArgs        命令数组
 * @param int   $timeoutSeconds 超时秒数
 * @return array{exit_code:int,stdout:string,stderr:string}
 */
function runIsolatedCommand(array $cmdArgs, int $timeoutSeconds = 10): array
{
    $proc = proc_open($cmdArgs, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    assertCronExecCmd(is_resource($proc), '无法启动测试 CLI 子进程: ' . implode(' ', $cmdArgs));

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $capturedExitCode = null;
    $deadline = microtime(true) + $timeoutSeconds;

    while (true) {
        $chunkOut = stream_get_contents($pipes[1]);
        if (is_string($chunkOut) && $chunkOut !== '') {
            $stdout .= $chunkOut;
        }
        $chunkErr = stream_get_contents($pipes[2]);
        if (is_string($chunkErr) && $chunkErr !== '') {
            $stderr .= $chunkErr;
        }

        $status = proc_get_status($proc);
        if (!($status['running'] ?? false)) {
            if ($capturedExitCode === null) {
                $capturedExitCode = (int) ($status['exitcode'] ?? 1);
            }
            break;
        }

        if (microtime(true) >= $deadline) {
            @proc_terminate($proc);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            @proc_close($proc);
            throw new RuntimeException('CLI 子进程执行超时: ' . implode(' ', $cmdArgs));
        }

        usleep(20000);
    }

    $remOut = stream_get_contents($pipes[1]);
    if (is_string($remOut)) {
        $stdout .= $remOut;
    }
    $remErr = stream_get_contents($pipes[2]);
    if (is_string($remErr)) {
        $stderr .= $remErr;
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closeCode = proc_close($proc);

    return [
        'exit_code' => $capturedExitCode ?? ($closeCode >= 0 ? $closeCode : 1),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

/**
 * 安全递归清理临时目录（不跟随 symlink）
 *
 * @param string $dir 目录路径
 * @return void
 */
function cleanupExecTestDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isLink() || !$item->isDir()) {
            @unlink($item->getPathname());
        } else {
            @rmdir($item->getPathname());
        }
    }
    @rmdir($dir);
}

$tp6Root = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_exec_test_' . uniqid('', true);
$tempProjectRoot = $tempRoot . '/project';
$dbFile = $tempRoot . '/cron_exec.sqlite';
$recordFile = $tempRoot . '/exec_records.json';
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
    // 1. 源码、安装 SQL 与数据库迁移核查
    $execSource = file_get_contents($tp6Root . '/app/common/command/cron/Exec.php');
    assertCronExecCmd(
        is_string($execSource) && strpos($execSource, '->runAction()') !== false,
        'Exec.php 按 ID 执行分支必须复用模型 runAction() 方法'
    );

    $commonSql = file_get_contents($tp6Root . '/app/common/install/Common.sql');
    assertCronExecCmd(
        is_string($commonSql)
        && preg_match('/CREATE TABLE `cms_cron_log`.*?`cron_id`\s+int\(10\)\s+unsigned\s+NOT NULL/is', $commonSql) === 1,
        'Common.sql 中 cms_cron_log.cron_id 必须定义为 int(10) unsigned NOT NULL'
    );

    $migrationFile = $tp6Root . '/database/migrations/20261203000000_widen_cron_log_cron_id_unsigned.php';
    assertCronExecCmd(is_file($migrationFile), '缺少 cron_log.cron_id 无符号调整迁移文件');
    require_once $migrationFile;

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
            return $tableName === 'cms_cron_log';
        }

        public function hasColumn(string $tableName, string $columnName): bool
        {
            return $tableName === 'cms_cron_log' && $columnName === 'cron_id';
        }

        public function getAttribute(int $attribute)
        {
            if ($attribute === PDO::ATTR_SERVER_VERSION) {
                return '8.0.0';
            }
            return parent::getAttribute($attribute);
        }

        public function execute(string $sql, array $params = []): int
        {
            $this->executedSql[] = $sql;
            return 1;
        }
    };
    $prefixedMysql = new TablePrefixAdapter($mysqlSpy);
    $mysqlMigration = new WidenCronLogCronIdUnsigned('test', 20261203000000);
    $mysqlMigration->setAdapter($prefixedMysql);
    $mysqlMigration->up();
    $mysqlMigration->down();

    $alterSqls = array_values(array_filter(
        $mysqlSpy->executedSql,
        static fn (string $sql): bool => strpos($sql, 'ALTER TABLE `cms_cron_log`') === 0
    ));
    assertCronExecCmd(
        count($alterSqls) === 2
        && $alterSqls[0] === "ALTER TABLE `cms_cron_log` CHANGE `cron_id` `cron_id` INT(10) unsigned NOT NULL COMMENT '计划任务ID'"
        && $alterSqls[1] === "ALTER TABLE `cms_cron_log` CHANGE `cron_id` `cron_id` INT(11) NOT NULL COMMENT '计划任务ID'",
        'MysqlAdapter 迁移 DDL 不符合预期: ' . json_encode($mysqlSpy->executedSql, JSON_UNESCAPED_UNICODE)
    );

    $sqliteAdapter = new SQLiteAdapter(['memory' => true, 'name' => 'sqlite_mig_test', 'table_prefix' => 'cms_']);
    $prefixedSqlite = new TablePrefixAdapter($sqliteAdapter);
    $prefixedSqlite->execute('CREATE TABLE `cms_cron_log` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `cron_id` INTEGER NOT NULL, `start_time` INTEGER NOT NULL, `end_time` INTEGER NOT NULL, `result` INTEGER NOT NULL DEFAULT 1, `use_time` INTEGER NOT NULL DEFAULT 0, `result_msg` TEXT)');
    $sqliteMigration = new WidenCronLogCronIdUnsigned('test', 20261203000000);
    $sqliteMigration->setAdapter($prefixedSqlite);
    $sqliteMigration->up();
    $sqliteMigration->down();

    // 2. 创建隔离项目目录、严格模式 SQLite 文件库及测试任务定义
    if (!mkdir($tempProjectRoot . '/runtime', 0777, true) && !is_dir($tempProjectRoot . '/runtime')) {
        throw new RuntimeException('创建临时 runtime 目录失败');
    }
    if (!mkdir($tempProjectRoot . '/config', 0777, true) && !is_dir($tempProjectRoot . '/config')) {
        throw new RuntimeException('创建临时 config 目录失败');
    }
    symlink($tp6Root . '/app', $tempProjectRoot . '/app');
    symlink($tp6Root . '/vendor', $tempProjectRoot . '/vendor');
    foreach (glob($tp6Root . '/config/*.php') ?: [] as $cfgFile) {
        $base = basename($cfgFile);
        if ($base === 'database.php' || $base === 'cache.php') {
            continue;
        }
        symlink($cfgFile, $tempProjectRoot . '/config/' . $base);
    }
    file_put_contents($tempProjectRoot . '/.env', "APP_DEBUG = false\n");

    file_put_contents(
        $tempProjectRoot . '/config/database.php',
        "<?php\nreturn " . var_export([
            'default' => 'cron_exec_sqlite',
            'auto_timestamp' => false,
            'datetime_format' => 'Y-m-d H:i:s',
            'connections' => [
                'cron_exec_sqlite' => [
                    'type' => 'sqlite',
                    'database' => $dbFile,
                    'prefix' => '',
                    'fields_strict' => true,
                    'params' => [PDO::ATTR_TIMEOUT => 5],
                ],
            ],
        ], true) . ";\n"
    );
    file_put_contents(
        $tempProjectRoot . '/config/cache.php',
        "<?php\nreturn " . var_export([
            'default' => 'file',
            'stores' => [
                'file' => [
                    'type' => 'File',
                    'path' => $tempProjectRoot . '/runtime/cache',
                    'prefix' => '',
                    'expire' => 0,
                    'tag_prefix' => 'tag:',
                    'serialize' => [],
                ],
            ],
        ], true) . ";\n"
    );

    $tasksPhp = sprintf(
        <<<'PHP'
<?php
use app\common\cronscript\CronScript;

class CronExecRecordHelper
{
    public static function record(string $tag, $cronId): void
    {
        $file = %s;
        $rows = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $rows[] = ['tag' => $tag, 'cron_id' => $cronId];
        file_put_contents($file, json_encode($rows));
    }
}

class CronExecSuccessTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('success', $cronId);
        return self::createReturn(true, ['received_cron_id' => $cronId], '执行成功');
    }
}

class CronExecStatsArrayTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('stats', $cronId);
        return ['total' => 2, 'success' => 2, 'error' => 0];
    }
}

class CronExecReturnFalseTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('return_false', $cronId);
        return false;
    }
}

class CronExecReturnNullTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('return_null', $cronId);
        return null;
    }
}

class CronExecThrowTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('throw', $cronId);
        throw new RuntimeException('exec_id_failed_exception');
    }
}

class CronExecEmptyExceptionTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('empty_throw', $cronId);
        throw new RuntimeException('');
    }
}

class CronExecExplicitFailTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('explicit_fail', $cronId);
        return self::createReturn(false, ['received_cron_id' => $cronId], 'explicit_fail_msg');
    }
}

class CronExecOversizedFailTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('oversized_fail', $cronId);
        return self::createReturn(
            false,
            ['received_cron_id' => $cronId],
            'oversized_fail_prefix_' . str_repeat('a', 70000)
        );
    }
}

class CronExecOversizedCodeFailTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('oversized_code', $cronId);
        return [
            'status' => false,
            'code' => str_repeat('C', 70000),
            'msg' => 'code_overflow_msg',
        ];
    }
}

class CronExecDeepNestedFailTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('deep_nested', $cronId);
        $nested = ['leaf' => 'ok'];
        for ($i = 0; $i < 520; $i++) {
            $nested = ['next' => $nested];
        }
        return [
            'status' => false,
            'msg' => 'deep_nested_fail',
            'data' => $nested,
        ];
    }
}

class CronExecOversizedThrowTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('oversized_throw', $cronId);
        throw new RuntimeException('oversized_throw_' . str_repeat('e', 70000));
    }
}

class CronExecEmojiThrowTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('emoji_throw', $cronId);
        throw new RuntimeException('emoji_throw_🧪_' . str_repeat('e', 70000));
    }
}

class CronExecPathThrowTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('path_throw', $cronId);
        throw new RuntimeException('读取 /srv/private/probe.json 失败');
    }
}

class CronExecPathFailTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('path_fail', $cronId);
        return self::createReturn(false, ['secret_file' => '/srv/private/probe.json'], '读取 /srv/private/probe.json 失败');
    }
}

class CronExecIllegalTarget
{
    public function __construct()
    {
        CronExecRecordHelper::record('illegal_ctor', -1);
    }

    public function run($cronId)
    {
        CronExecRecordHelper::record('illegal_run', $cronId);
        return true;
    }
}
PHP,
        var_export($recordFile, true)
    );
    file_put_contents($tempRoot . '/ExecTestTasks.php', $tasksPhp);

    $thinkPhp = sprintf(
        "<?php\nnamespace think;\nrequire %s;\nrequire_once %s;\nexit((new App(%s))->console->run());\n",
        var_export($tp6Root . '/vendor/autoload.php', true),
        var_export($tempRoot . '/ExecTestTasks.php', true),
        var_export($tempProjectRoot, true)
    );
    $thinkEntry = $tempProjectRoot . '/think';
    file_put_contents($thinkEntry, $thinkPhp);

    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('CREATE TABLE cron (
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
    // 严格模拟 MySQL INT(10) UNSIGNED 与 TEXT (65,535 字节) 约束
    $pdo->exec('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0 CHECK (typeof(cron_id) = \'integer\' AND cron_id >= 0 AND cron_id <= 4294967295),
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        result INTEGER NOT NULL DEFAULT 0,
        use_time INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT CHECK (result_msg IS NULL OR length(CAST(result_msg AS BLOB)) <= 65535)
    )');

    $now = time();
    $insertCron = $pdo->prepare('INSERT INTO cron (cron_id, type, subject, loop_type, loop_daytime, cron_file, isopen, created_time, modified_time, next_time, data) VALUES (?, 0, ?, ?, ?, ?, 1, ?, 0, ?, ?)');
    $insertCron->execute([42, '正常ID任务', 'hour', '0-0-10', 'CronExecSuccessTask', $now, $now + 3600, '']);
    $insertCron->execute([43, '异常ID任务', 'hour', '0-0-10', 'CronExecThrowTask', $now, $now + 3600, '']);
    $insertCron->execute([44, '非法类名ID任务', 'hour', '0-0-10', 'CronExecIllegalTarget', $now, $now + 3600, '']);
    $insertCron->execute([45, '显式失败返回ID任务', 'hour', '0-0-10', 'CronExecExplicitFailTask', $now, $now + 3600, '']);
    $insertCron->execute([46, '裸false返回ID任务', 'hour', '0-0-10', 'CronExecReturnFalseTask', $now, $now + 3600, '']);
    $insertCron->execute([47, 'null返回ID任务', 'hour', '0-0-10', 'CronExecReturnNullTask', $now, $now + 3600, '']);
    $insertCron->execute([48, '统计数组ID任务', 'hour', '0-0-10', 'CronExecStatsArrayTask', $now, $now + 3600, '']);
    $insertCron->execute([49, '空异常消息ID任务', 'hour', '0-0-10', 'CronExecEmptyExceptionTask', $now, $now + 3600, '']);
    $insertCron->execute([50, '超长失败日志任务', 'hour', '0-0-10', 'CronExecOversizedFailTask', $now, $now + 3600, '']);
    $insertCron->execute([51, '超长code失败任务', 'hour', '0-0-10', 'CronExecOversizedCodeFailTask', $now, $now + 3600, '']);
    $insertCron->execute([52, '超深嵌套失败任务', 'hour', '0-0-10', 'CronExecDeepNestedFailTask', $now, $now + 3600, '']);
    $insertCron->execute([53, '超长异常堆栈任务', 'hour', '0-0-10', 'CronExecOversizedThrowTask', $now, $now + 3600, '']);
    $insertCron->execute([54, '含路径异常任务', 'hour', '0-0-10', 'CronExecPathThrowTask', $now, $now + 3600, '']);
    $insertCron->execute([55, '含路径失败任务', 'hour', '0-0-10', 'CronExecPathFailTask', $now, $now + 3600, '']);
    $insertCron->execute([56, '含emoji超长异常任务', 'hour', '0-0-10', 'CronExecEmojiThrowTask', $now, $now + 3600, '']);
    $insertCron->execute([2147483648, '超越有符号INT32任务', 'hour', '0-0-10', 'CronExecSuccessTask', $now, $now + 3600, '']);
    $insertCron->execute([4294967295, '最大UNSIGNED INT任务', 'hour', '0-0-10', 'CronExecSuccessTask', $now, $now + 3600, '']);
    $insertCron->execute([9223372036854775807, '浮点溢出饱和陷阱任务', 'hour', '0-0-10', 'CronExecSuccessTask', $now, $now + 3600, '']);

    // 3. 按 --id=42 执行成功任务：脚本收到真实 cron_id=42、写入对应成功日志、退出码 0
    @unlink($recordFile);
    $resIdOk = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '42']);
    assertCronExecCmd(
        $resIdOk['exit_code'] === 0 && strpos($resIdOk['stdout'], '执行完成') !== false,
        'cron:exec --id 42 应返回退出码 0 并输出执行完成，实际: ' . json_encode($resIdOk, JSON_UNESCAPED_UNICODE)
    );
    $recordsOk = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($recordsOk) && count($recordsOk) === 1
        && ($recordsOk[0]['tag'] ?? '') === 'success'
        && (int) ($recordsOk[0]['cron_id'] ?? 0) === 42,
        '按 ID 执行时脚本必须收到真实 cron_id=42，实际: ' . json_encode($recordsOk)
    );
    $logs42 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 42')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs42) === 1
        && (int) $logs42[0]['result'] === CronLogModel::RESULT_SUCCESS
        && strpos((string) $logs42[0]['result_msg'], '"received_cron_id":42') !== false,
        '按 ID=42 执行应写入归属 cron_id=42 的成功日志，实际: ' . json_encode($logs42, JSON_UNESCAPED_UNICODE)
    );

    // 4. 按 --id=45 / 46 执行显式失败与裸 false：记录 RESULT_FAIL、保留真实 ID、非零退出码
    @unlink($recordFile);
    $resIdExplicitFail = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '45']);
    $outExplicitFail = $resIdExplicitFail['stdout'] . $resIdExplicitFail['stderr'];
    assertCronExecCmd(
        $resIdExplicitFail['exit_code'] !== 0
        && strpos($outExplicitFail, 'cron_id=45') !== false
        && strpos($outExplicitFail, 'explicit_fail_msg') !== false,
        'cron:exec --id 45 显式失败应返回非零退出码并输出 cron_id=45 与简短原因: ' . json_encode($resIdExplicitFail, JSON_UNESCAPED_UNICODE)
    );
    $rec45 = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($rec45) && count($rec45) === 1 && (int) ($rec45[0]['cron_id'] ?? 0) === 45,
        '按 ID=45 执行时脚本必须收到真实 cron_id=45'
    );
    $logs45 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 45')->fetchAll(PDO::FETCH_ASSOC);
    $decoded45 = json_decode((string) ($logs45[0]['result_msg'] ?? ''), true);
    assertCronExecCmd(
        count($logs45) === 1
        && (int) $logs45[0]['result'] === CronLogModel::RESULT_FAIL
        && is_array($decoded45)
        && ($decoded45['status'] ?? true) === false
        && ($decoded45['msg'] ?? '') === 'explicit_fail_msg'
        && (int) ($decoded45['data']['received_cron_id'] ?? 0) === 45,
        '按 ID=45 显式失败应写入 RESULT_FAIL 日志并保留真实 ID 与失败原因'
    );

    @unlink($recordFile);
    $resIdFalse = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '46']);
    $outIdFalse = $resIdFalse['stdout'] . $resIdFalse['stderr'];
    assertCronExecCmd(
        $resIdFalse['exit_code'] !== 0
        && strpos($outIdFalse, 'cron_id=46') !== false,
        'cron:exec --id 46 返回 false 时应返回非零退出码并包含 cron_id=46'
    );
    $rec46 = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($rec46) && count($rec46) === 1 && (int) ($rec46[0]['cron_id'] ?? 0) === 46,
        '按 ID=46 执行时脚本必须收到真实 cron_id=46'
    );
    $logs46 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 46')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs46) === 1 && (int) $logs46[0]['result'] === CronLogModel::RESULT_FAIL,
        '按 ID=46 返回裸 false 应写入 RESULT_FAIL 日志'
    );

    // 5. 超长结果、超长 code、超深嵌套、超长异常堆栈在 TEXT(65535) 约束下仍准确写日志并返回退出码 1
    @unlink($recordFile);
    $resId50 = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '50']);
    assertCronExecCmd($resId50['exit_code'] === 1, 'cron:exec --id 50 超长失败日志不得返回 255，应返回 1');
    $logs50 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 50')->fetchAll(PDO::FETCH_ASSOC);
    $msg50 = (string) ($logs50[0]['result_msg'] ?? '');
    $dec50 = json_decode($msg50, true);
    assertCronExecCmd(
        count($logs50) === 1
        && (int) $logs50[0]['result'] === CronLogModel::RESULT_FAIL
        && strlen($msg50) <= 65535
        && is_array($dec50)
        && ($dec50['status'] ?? true) === false
        && ($dec50['truncated'] ?? false) === true
        && strpos((string) ($dec50['msg'] ?? ''), 'oversized_fail_prefix_') === 0,
        'cron_id=50 超长失败结构应写入 <=65535 字节的有效失败 JSON 且保留前缀原因'
    );

    @unlink($recordFile);
    $resId51 = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '51']);
    assertCronExecCmd($resId51['exit_code'] === 1, 'cron:exec --id 51 超长 code 应返回退出码 1');
    $logs51 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 51')->fetchAll(PDO::FETCH_ASSOC);
    $msg51 = (string) ($logs51[0]['result_msg'] ?? '');
    $dec51 = json_decode($msg51, true);
    assertCronExecCmd(
        count($logs51) === 1
        && (int) $logs51[0]['result'] === CronLogModel::RESULT_FAIL
        && strlen($msg51) <= 65535
        && is_array($dec51)
        && ($dec51['status'] ?? true) === false
        && ($dec51['msg'] ?? '') === 'code_overflow_msg',
        'cron_id=51 超长 code 应保留完整失败原因且不超过 TEXT 上限'
    );

    @unlink($recordFile);
    $resId52 = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '52']);
    assertCronExecCmd($resId52['exit_code'] === 1, 'cron:exec --id 52 超深嵌套失败应返回退出码 1');
    $logs52 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 52')->fetchAll(PDO::FETCH_ASSOC);
    $msg52 = (string) ($logs52[0]['result_msg'] ?? '');
    $dec52 = json_decode($msg52, true);
    assertCronExecCmd(
        count($logs52) === 1
        && (int) $logs52[0]['result'] === CronLogModel::RESULT_FAIL
        && strlen($msg52) <= 65535
        && is_array($dec52)
        && ($dec52['status'] ?? true) === false
        && ($dec52['msg'] ?? '') === 'deep_nested_fail',
        'cron_id=52 超深嵌套应落盘为可默认 json_decode 解析的有效失败 JSON'
    );

    @unlink($recordFile);
    $resId53 = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '53']);
    assertCronExecCmd($resId53['exit_code'] === 1, 'cron:exec --id 53 超长异常堆栈应返回退出码 1');
    $logs53 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 53')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs53) === 1
        && (int) $logs53[0]['result'] === CronLogModel::RESULT_FAIL
        && strlen((string) $logs53[0]['result_msg']) <= 65535,
        'cron_id=53 超长异常日志应截断至 <=65535 字节并成功落库'
    );

    @unlink($recordFile);
    $resId56 = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '56']);
    assertCronExecCmd($resId56['exit_code'] === 1, 'cron:exec --id 56 含 emoji 超长异常应返回退出码 1');
    $logs56 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 56')->fetchAll(PDO::FETCH_ASSOC);
    $msg56 = (string) ($logs56[0]['result_msg'] ?? '');
    assertCronExecCmd(
        count($logs56) === 1
        && (int) $logs56[0]['result'] === CronLogModel::RESULT_FAIL
        && strlen($msg56) <= 65535
        && preg_match('//u', $msg56) === 1
        && preg_match('/[\x{10000}-\x{10FFFF}]/u', $msg56) === 0
        && strpos($msg56, 'emoji_throw_') === 0,
        'cron_id=56 含 emoji 超长异常日志必须清理四字节字符、截断至 <=65535 字节并保持合法 UTF-8'
    );

    // 6. 向后兼容：--id=47 (null) 与 --id=48 (无 status 统计数组) 仍退出 0 并记成功
    foreach ([47 => 'return_null', 48 => 'stats'] as $compatId => $tag) {
        @unlink($recordFile);
        $resCompat = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', (string) $compatId]);
        assertCronExecCmd(
            $resCompat['exit_code'] === 0,
            '兼容旧返回值任务 cron_id=' . $compatId . ' 应保持退出码 0'
        );
        $logsCompat = $pdo->query('SELECT * FROM cron_log WHERE cron_id = ' . $compatId)->fetchAll(PDO::FETCH_ASSOC);
        assertCronExecCmd(
            count($logsCompat) === 1 && (int) $logsCompat[0]['result'] === CronLogModel::RESULT_SUCCESS,
            '兼容旧返回值任务 cron_id=' . $compatId . ' 应记录 RESULT_SUCCESS'
        );
    }

    // 7. 脱敏输出与 -v 详细输出：默认输出不泄露文件路径和堆栈，-v 与 cron_log 保留完整信息
    @unlink($recordFile);
    $resIdFail = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '43']);
    $outIdFail = $resIdFail['stdout'] . $resIdFail['stderr'];
    assertCronExecCmd(
        $resIdFail['exit_code'] !== 0
        && strpos($outIdFail, 'cron_id=43') !== false
        && strpos($outIdFail, 'exec_id_failed_exception') !== false
        && strpos($outIdFail, '#0') === false
        && strpos($outIdFail, 'ExecTestTasks.php') === false
        && strpos($outIdFail, ' 第 ') === false,
        'cron:exec --id 43 默认输出仅应包含任务 ID 与简短异常信息，不得泄露路径与堆栈: ' . json_encode($resIdFail, JSON_UNESCAPED_UNICODE)
    );
    $recordsFail = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($recordsFail) && count($recordsFail) === 1
        && (int) ($recordsFail[0]['cron_id'] ?? 0) === 43,
        '失败任务执行时也应收到真实 cron_id=43'
    );
    $logs43 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 43')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs43) === 1
        && (int) $logs43[0]['result'] === CronLogModel::RESULT_FAIL
        && strpos((string) $logs43[0]['result_msg'], 'exec_id_failed_exception') !== false
        && strpos((string) $logs43[0]['result_msg'], '#0') !== false,
        '按 ID=43 失败应写入含完整堆栈的 RESULT_FAIL 日志'
    );

    @unlink($recordFile);
    $resIdEmptyEx = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '49']);
    $outIdEmptyEx = $resIdEmptyEx['stdout'] . $resIdEmptyEx['stderr'];
    assertCronExecCmd(
        $resIdEmptyEx['exit_code'] !== 0
        && strpos($outIdEmptyEx, 'cron_id=49') !== false
        && strpos($outIdEmptyEx, '#0') === false
        && strpos($outIdEmptyEx, 'ExecTestTasks.php') === false,
        'cron:exec --id 49 空消息异常在默认输出中不得回退到第 2 行泄露文件路径: ' . json_encode($resIdEmptyEx, JSON_UNESCAPED_UNICODE)
    );

    @unlink($recordFile);
    $resId54 = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '54']);
    $outId54 = $resId54['stdout'] . $resId54['stderr'];
    assertCronExecCmd(
        $resId54['exit_code'] === 1
        && strpos($outId54, 'cron_id=54') !== false
        && strpos($outId54, '读取 [path] 失败') !== false
        && strpos($outId54, '/srv/private/probe.json') === false
        && strpos($outId54, '#0') === false
        && strpos($outId54, 'ExecTestTasks.php') === false,
        'cron:exec --id 54 默认输出应对首行文件路径脱敏: ' . json_encode($resId54, JSON_UNESCAPED_UNICODE)
    );
    $logs54 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 54')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs54) === 1
        && strpos((string) $logs54[0]['result_msg'], '/srv/private/probe.json') !== false
        && strpos((string) $logs54[0]['result_msg'], '#0') !== false,
        'cron_id=54 数据库日志应原样保留路径与堆栈'
    );
    $resId54Verbose = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '54', '-v']);
    $outId54Verbose = $resId54Verbose['stdout'] . $resId54Verbose['stderr'];
    assertCronExecCmd(
        $resId54Verbose['exit_code'] === 1
        && strpos($outId54Verbose, '/srv/private/probe.json') !== false
        && strpos($outId54Verbose, '#0') !== false,
        'cron:exec --id 54 -v 应输出完整异常信息、路径与堆栈'
    );

    @unlink($recordFile);
    $resId55 = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '55']);
    $outId55 = $resId55['stdout'] . $resId55['stderr'];
    assertCronExecCmd(
        $resId55['exit_code'] === 1
        && strpos($outId55, 'cron_id=55') !== false
        && strpos($outId55, '读取 [path] 失败') !== false
        && strpos($outId55, '/srv/private/probe.json') === false,
        'cron:exec --id 55 默认输出应对显式失败消息中的路径脱敏: ' . json_encode($resId55, JSON_UNESCAPED_UNICODE)
    );
    $logs55 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 55')->fetchAll(PDO::FETCH_ASSOC);
    $dec55 = json_decode((string) ($logs55[0]['result_msg'] ?? ''), true);
    assertCronExecCmd(
        count($logs55) === 1
        && is_array($dec55)
        && ($dec55['msg'] ?? '') === '读取 /srv/private/probe.json 失败',
        'cron_id=55 数据库日志应原样保留显式失败完整信息'
    );
    $resId55Verbose = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '55', '-v']);
    $outId55Verbose = $resId55Verbose['stdout'] . $resId55Verbose['stderr'];
    $hasRawPath55 = strpos($outId55Verbose, '/srv/private/probe.json') !== false
        || strpos($outId55Verbose, '\\/srv\\/private\\/probe.json') !== false;
    assertCronExecCmd(
        $resId55Verbose['exit_code'] === 1
        && $hasRawPath55
        && strpos($outId55Verbose, 'secret_file') !== false,
        'cron:exec --id 55 -v 应输出完整失败结构与路径: ' . json_encode($resId55Verbose, JSON_UNESCAPED_UNICODE)
    );

    // 8. 无符号 INT 边界 ID：2147483648 与 4294967295 可正常执行并落库 cron_log
    foreach ([2147483648, 4294967295] as $boundaryId) {
        @unlink($recordFile);
        $resBoundary = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', (string) $boundaryId]);
        assertCronExecCmd(
            $resBoundary['exit_code'] === 0,
            '合法无符号边界 ID=' . $boundaryId . ' 应执行成功: ' . json_encode($resBoundary, JSON_UNESCAPED_UNICODE)
        );
        $recBoundary = json_decode((string) file_get_contents($recordFile), true);
        assertCronExecCmd(
            is_array($recBoundary) && count($recBoundary) === 1 && (string) ($recBoundary[0]['cron_id'] ?? '') === (string) $boundaryId,
            '边界 ID=' . $boundaryId . ' 脚本必须收到准确 ID'
        );
        $logsBoundary = $pdo->query('SELECT * FROM cron_log WHERE cron_id = ' . $boundaryId)->fetchAll(PDO::FETCH_ASSOC);
        assertCronExecCmd(
            count($logsBoundary) === 1
            && (int) $logsBoundary[0]['result'] === CronLogModel::RESULT_SUCCESS
            && strpos((string) $logsBoundary[0]['result_msg'], '"received_cron_id":' . $boundaryId) !== false,
            '边界 ID=' . $boundaryId . ' 必须成功落库并归属准确 cron_id'
        );
    }

    // 9. 按 --id=44 执行库内非法类任务：不得实例化目标类、记录 FAIL 日志、退出码非零
    @unlink($recordFile);
    $resIdIllegal = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '44']);
    assertCronExecCmd(
        $resIdIllegal['exit_code'] !== 0 && !is_file($recordFile),
        'cron:exec --id 44 为非法类时不得实例化目标类且必须返回非零退出码'
    );
    $logs44 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 44')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs44) === 1 && (int) $logs44[0]['result'] === CronLogModel::RESULT_FAIL,
        '按 ID=44 非法类应写入 FAIL 日志'
    );

    // 10. 非法参数、空选项、重复选项、互斥绕过、越界溢出 ID 均不得执行任何脚本或写入日志
    $logCountBeforeInvalid = (int) $pdo->query('SELECT COUNT(*) FROM cron_log')->fetchColumn();
    $invalidInvocations = [
        [],
        ['--id', '0'],
        ['--id', '000'],
        ['--id', '-1'],
        ['--id=-1'],
        ['--id='],
        ['--class='],
        ['--id', ''],
        ['--class', ''],
        ['--id=', '--id=42'],
        ['--id=42', '--id='],
        ['--id', '42', '--id', '42'],
        ['--id', '42', '--id', '43'],
        ['--class=', '--class=CronExecSuccessTask'],
        ['--class=CronExecSuccessTask', '--class='],
        ['--class', 'CronExecSuccessTask', '--class', 'CronExecStatsArrayTask'],
        ['--id', '42abc'],
        ['--id', "42\n"],
        ['--id', '99999'],
        ['--id', '4294967296'],
        ['--id', '9223372036854775808'],
        ['--id', '42', '--class', 'CronExecSuccessTask'],
        ['--id', '--class', 'CronExecSuccessTask'],
        ['--class', '--id', '42'],
        ['--class=', '--id', '42'],
        ['--id=', '--class', 'CronExecSuccessTask'],
        ['--id', '', '--class', 'CronExecSuccessTask'],
        ['--class', '', '--id', '42'],
    ];
    foreach ($invalidInvocations as $badArgs) {
        @unlink($recordFile);
        $badRes = runIsolatedCommand(array_merge([PHP_BINARY, $thinkEntry, 'cron:exec'], $badArgs));
        assertCronExecCmd(
            $badRes['exit_code'] !== 0 && !is_file($recordFile),
            '非法/越界/重复/空选项调用 ' . json_encode($badArgs) . ' 必须返回非零退出码且不得执行任何脚本，实际: '
            . json_encode($badRes, JSON_UNESCAPED_UNICODE)
        );
    }
    $logCountAfterInvalid = (int) $pdo->query('SELECT COUNT(*) FROM cron_log')->fetchColumn();
    assertCronExecCmd($logCountAfterInvalid === $logCountBeforeInvalid, '非法参数调用不得写入任何 cron_log');

    // 11. 保留按 --class 执行用法：默认脱敏、-v 完整输出、成功与兼容返回值返回 0（不写 cron_log）
    @unlink($recordFile);
    $resClassOk = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', 'CronExecSuccessTask']);
    assertCronExecCmd(
        $resClassOk['exit_code'] === 0 && strpos($resClassOk['stdout'], '执行完成') !== false,
        '按 --class 执行成功应返回 0'
    );
    $recordsClassOk = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($recordsClassOk) && count($recordsClassOk) === 1 && (int) ($recordsClassOk[0]['cron_id'] ?? -1) === 0,
        '按 --class 执行时应保留传入 cronId=0 的既有行为'
    );

    foreach (['CronExecStatsArrayTask', 'CronExecReturnNullTask'] as $compatClass) {
        $resClassCompat = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', $compatClass]);
        assertCronExecCmd($resClassCompat['exit_code'] === 0, '按 --class 执行 ' . $compatClass . ' 应保持退出码 0');
    }

    $resClassPathFail = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', 'CronExecPathFailTask']);
    $outClassPathFail = $resClassPathFail['stdout'] . $resClassPathFail['stderr'];
    assertCronExecCmd(
        $resClassPathFail['exit_code'] === 1
        && strpos($outClassPathFail, '读取 [path] 失败') !== false
        && strpos($outClassPathFail, '/srv/private/probe.json') === false,
        '按 --class 执行 CronExecPathFailTask 默认输出应对路径脱敏'
    );

    $resClassPathFailVerbose = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', 'CronExecPathFailTask', '-v']);
    $outClassPathFailVerbose = $resClassPathFailVerbose['stdout'] . $resClassPathFailVerbose['stderr'];
    $hasClassRawPath = strpos($outClassPathFailVerbose, '/srv/private/probe.json') !== false
        || strpos($outClassPathFailVerbose, '\\/srv\\/private\\/probe.json') !== false;
    assertCronExecCmd(
        $resClassPathFailVerbose['exit_code'] === 1
        && $hasClassRawPath
        && strpos($outClassPathFailVerbose, 'secret_file') !== false,
        '按 --class 执行 CronExecPathFailTask -v 应展示完整失败详情与路径: ' . json_encode($resClassPathFailVerbose, JSON_UNESCAPED_UNICODE)
    );

    $resClassPathThrow = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', 'CronExecPathThrowTask']);
    $outClassPathThrow = $resClassPathThrow['stdout'] . $resClassPathThrow['stderr'];
    assertCronExecCmd(
        $resClassPathThrow['exit_code'] === 1
        && strpos($outClassPathThrow, '读取 [path] 失败') !== false
        && strpos($outClassPathThrow, '/srv/private/probe.json') === false
        && strpos($outClassPathThrow, '#0') === false,
        '按 --class 执行 CronExecPathThrowTask 默认输出应对路径与堆栈脱敏'
    );

    $resClassPathThrowVerbose = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', 'CronExecPathThrowTask', '-v']);
    $outClassPathThrowVerbose = $resClassPathThrowVerbose['stdout'] . $resClassPathThrowVerbose['stderr'];
    assertCronExecCmd(
        $resClassPathThrowVerbose['exit_code'] === 1
        && strpos($outClassPathThrowVerbose, '/srv/private/probe.json') !== false
        && strpos($outClassPathThrowVerbose, '#0') !== false,
        '按 --class 执行 CronExecPathThrowTask -v 应展示完整异常消息、路径与堆栈'
    );

    foreach ([
        ['--class', 'CronExecExplicitFailTask'],
        ['--class', 'CronExecReturnFalseTask'],
        ['--class', 'CronExecThrowTask'],
        ['--class', 'CronExecIllegalTarget'],
        ['--class', 'NonExistentCronScriptClass'],
    ] as $failClassArgs) {
        $failClassRes = runIsolatedCommand(array_merge([PHP_BINARY, $thinkEntry, 'cron:exec'], $failClassArgs));
        $outFailClass = $failClassRes['stdout'] . $failClassRes['stderr'];
        assertCronExecCmd(
            $failClassRes['exit_code'] !== 0
            && strpos($outFailClass, '#0') === false
            && strpos($outFailClass, 'ExecTestTasks.php') === false,
            '按 --class 失败/异常/非法调用 ' . json_encode($failClassArgs) . ' 必须返回非零退出码且默认不泄露堆栈'
        );
    }

    $logCountEnd = (int) $pdo->query('SELECT COUNT(*) FROM cron_log')->fetchColumn();
    assertCronExecCmd($logCountEnd === $logCountBeforeInvalid, '按 --class 执行不应写入任务归属日志');

    echo "cron_exec_command_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupExecTestDir($tempRoot);
}

if ($exitCode !== 0) {
    exit($exitCode);
}
