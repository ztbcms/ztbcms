<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Db\Adapter\SQLiteAdapter;
use Phinx\Db\Adapter\TablePrefixAdapter;
use app\admin\service\AdminUserService;
use app\common\libs\helper\PasswordHelper;
use app\common\libs\helper\SqlHelper;
use app\common\model\cron\CronConfigModel;
use app\downloader\service\DownloaderService;
use think\App;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/database/migrations/20261229020000_fix_schema_compatibility_and_column_widths.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertSchema(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertSchemaSame($expected, $actual, string $message): void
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

/**
 * 内存可编程 MySQL Adapter 测试桩：
 * 模拟 SHOW FULL COLUMNS / SHOW INDEX / SHOW TABLE STATUS / COUNT(*) / 系统变量查询，
 * 并在执行 ALTER TABLE 时同步更新内存表元数据，从而完整验证迁移 up()/down()/幂等性/Pre-flight 校验。
 */
class FakeMysqlMigrationAdapter extends MysqlAdapter
{
    /** @var array<string, array> */
    public $tables = [];

    /** @var string[] */
    public $executedSql = [];

    /** @var array<string, int> */
    public $countOverrides = [];

    /**
     * 模拟 MySQL 系统变量：
     * - 字符串/整数值：直接返回该值；
     * - null：抛出 MySQL 1193 Unknown system variable；
     * - Throwable 实例：直接抛出该异常（用于模拟权限/连接故障）。
     *
     * @var array<string, mixed>
     */
    public $systemVariables = [
        'innodb_file_per_table'   => 'ON',
        'innodb_file_format'      => 'Barracuda',
        'innodb_large_prefix'     => 'ON',
        'sql_require_primary_key' => '0',
    ];

    public function __construct(array $options = [])
    {
        parent::__construct(array_merge(['adapter' => 'mysql'], $options));
    }

    public function connect(): void
    {
    }

    public function disconnect(): void
    {
    }

    public function hasTable(string $tableName): bool
    {
        return isset($this->tables[$tableName]);
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->executedSql[] = $sql;
        $this->applySimulatedAlter($sql);
        return 1;
    }

    public function fetchAll(string $sql): array
    {
        if (preg_match('/^SHOW FULL COLUMNS FROM `([^`]+)`$/i', $sql, $m) === 1) {
            $table = $m[1];
            return array_values($this->tables[$table]['columns'] ?? []);
        }
        if (preg_match('/^SHOW INDEX FROM `([^`]+)`$/i', $sql, $m) === 1) {
            $table = $m[1];
            return $this->tables[$table]['indexes'] ?? [];
        }
        throw new RuntimeException('未预期的 fetchAll SQL: ' . $sql);
    }

    public function fetchRow(string $sql)
    {
        if (preg_match("/^SHOW TABLE STATUS WHERE Name = '([^']+)'$/i", $sql, $m) === 1) {
            $table = stripslashes(str_replace("''", "'", $m[1]));
            if (!isset($this->tables[$table])) {
                return [];
            }
            return [
                'Name'       => $table,
                'Row_format' => $this->tables[$table]['row_format'] ?? 'Compact',
            ];
        }
        if (preg_match('/^SELECT @@([a-z0-9_]+) AS val$/i', $sql, $m) === 1) {
            $varName = strtolower($m[1]);
            if (!array_key_exists($varName, $this->systemVariables) || $this->systemVariables[$varName] === null) {
                throw new RuntimeException("SQLSTATE[HY000]: General error: 1193 Unknown system variable '{$varName}'", 1193);
            }
            $val = $this->systemVariables[$varName];
            if ($val instanceof Throwable) {
                throw $val;
            }
            return ['val' => $val];
        }
        if (stripos($sql, 'SELECT COUNT(*) AS cnt FROM') === 0) {
            foreach ($this->countOverrides as $pattern => $count) {
                if (strpos($sql, $pattern) !== false) {
                    return ['cnt' => $count];
                }
            }
            return ['cnt' => 0];
        }
        throw new RuntimeException('未预期的 fetchRow SQL: ' . $sql);
    }

    private function applySimulatedAlter(string $sql): void
    {
        if (preg_match('/^ALTER TABLE `([^`]+)`\s+(.+)$/is', $sql, $m) !== 1) {
            return;
        }
        $table = $m[1];
        $body = $m[2];
        if (!isset($this->tables[$table])) {
            return;
        }

        $clauses = $this->splitTopLevelClauses($body);
        foreach ($clauses as $clause) {
            $clause = trim($clause);
            if (preg_match('/^ROW_FORMAT\s*=\s*([A-Za-z]+)$/i', $clause, $rm) === 1) {
                $this->tables[$table]['row_format'] = ucfirst(strtolower($rm[1]));
                continue;
            }
            if (preg_match('/^DROP PRIMARY KEY$/i', $clause) === 1) {
                $this->tables[$table]['indexes'] = array_values(array_filter(
                    $this->tables[$table]['indexes'] ?? [],
                    static function (array $idx): bool {
                        return strtoupper((string) ($idx['Key_name'] ?? '')) !== 'PRIMARY';
                    }
                ));
                continue;
            }
            if (preg_match('/^DROP INDEX `([^`]+)`$/i', $clause, $dm) === 1) {
                $dropName = $dm[1];
                $this->tables[$table]['indexes'] = array_values(array_filter(
                    $this->tables[$table]['indexes'] ?? [],
                    static function (array $idx) use ($dropName): bool {
                        return (string) ($idx['Key_name'] ?? '') !== $dropName;
                    }
                ));
                continue;
            }
            if (preg_match('/^ADD PRIMARY KEY\s*\(([^)]+)\)$/i', $clause, $pm) === 1) {
                $cols = $this->parseIndexColList($pm[1]);
                $seq = 1;
                foreach ($cols as $col) {
                    $this->tables[$table]['indexes'][] = [
                        'Key_name'     => 'PRIMARY',
                        'Non_unique'   => 0,
                        'Seq_in_index' => $seq++,
                        'Column_name'  => $col,
                        'Sub_part'     => null,
                    ];
                }
                continue;
            }
            if (preg_match('/^ADD UNIQUE KEY `([^`]+)`\s*\(([^)]+)\)$/i', $clause, $um) === 1) {
                $keyName = $um[1];
                $cols = $this->parseIndexColList($um[2]);
                $seq = 1;
                foreach ($cols as $col) {
                    $this->tables[$table]['indexes'][] = [
                        'Key_name'     => $keyName,
                        'Non_unique'   => 0,
                        'Seq_in_index' => $seq++,
                        'Column_name'  => $col,
                        'Sub_part'     => null,
                    ];
                }
                continue;
            }
            if (preg_match('/^MODIFY COLUMN `([^`]+)`\s+(.+)$/i', $clause, $cm) === 1) {
                $colName = strtolower($cm[1]);
                $def = trim($cm[2]);
                $nullable = preg_match('/\bNOT\s+NULL\b/i', $def) !== 1;
                $default = null;
                if (preg_match("/\bDEFAULT\s+'([^']*)'/i", $def, $defM) === 1) {
                    $default = $defM[1];
                }
                $collation = null;
                if (preg_match('/\bCOLLATE\s+([A-Za-z0-9_]+)/i', $def, $colM) === 1) {
                    $collation = $colM[1];
                }
                $comment = '';
                if (preg_match("/\bCOMMENT\s+'((?:''|[^'])*)'/i", $def, $comM) === 1) {
                    $comment = str_replace("''", "'", $comM[1]);
                }
                $typePart = trim((string) preg_replace('/\s+(?:COLLATE\b.*|NOT\s+NULL|NULL|DEFAULT\b.*|COMMENT\b.*)$/i', '', $def));
                $this->tables[$table]['columns'][$colName] = [
                    'Field'     => $colName,
                    'Type'      => $typePart,
                    'Collation' => $collation,
                    'Null'      => $nullable ? 'YES' : 'NO',
                    'Default'   => $default,
                    'Extra'     => '',
                    'Comment'   => $comment,
                ];
            }
        }
    }

    private function splitTopLevelClauses(string $body): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $inQuote = false;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($inQuote) {
                $buf .= $ch;
                if ($ch === "'" && ($i + 1 >= $len || $body[$i + 1] !== "'")) {
                    $inQuote = false;
                } elseif ($ch === "'" && $i + 1 < $len && $body[$i + 1] === "'") {
                    $buf .= $body[++$i];
                }
                continue;
            }
            if ($ch === "'") {
                $inQuote = true;
                $buf .= $ch;
            } elseif ($ch === '(') {
                $depth++;
                $buf .= $ch;
            } elseif ($ch === ')') {
                $depth--;
                $buf .= $ch;
            } elseif ($ch === ',' && $depth === 0) {
                $parts[] = $buf;
                $buf = '';
            } else {
                $buf .= $ch;
            }
        }
        if (trim($buf) !== '') {
            $parts[] = $buf;
        }
        return $parts;
    }

    private function parseIndexColList(string $raw): array
    {
        $cols = [];
        foreach (explode(',', $raw) as $part) {
            $cols[] = strtolower(trim($part, " \t\n\r`"));
        }
        return $cols;
    }
}

/**
 * 构造升级前的完整存量老表元数据集合（带表前缀）
 */
function buildLegacySchemaTables(string $prefix): array
{
    return [
        $prefix . 'user_operate_log' => [
            'row_format' => 'Compact',
            'columns' => [
                'user_id' => ['Field' => 'user_id', 'Type' => 'smallint(6)', 'Collation' => null, 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => '操作帐号ID'],
                'ip'      => ['Field' => 'ip', 'Type' => 'char(20)', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => '', 'Extra' => '', 'Comment' => 'IP'],
            ],
            'indexes' => [],
        ],
        $prefix . 'attachment' => [
            'row_format' => 'Compact',
            'columns' => [
                'upload_ip' => ['Field' => 'upload_ip', 'Type' => 'varchar(16)', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => '', 'Extra' => '', 'Comment' => '上传ip'],
            ],
            'indexes' => [],
        ],
        $prefix . 'admin_panel' => [
            'row_format' => 'Compact',
            'columns' => [
                'mid'    => ['Field' => 'mid', 'Type' => 'mediumint(8) unsigned', 'Collation' => null, 'Null' => 'NO', 'Default' => '0', 'Extra' => '', 'Comment' => '菜单ID'],
                'userid' => ['Field' => 'userid', 'Type' => 'mediumint(8) unsigned', 'Collation' => null, 'Null' => 'NO', 'Default' => '0', 'Extra' => '', 'Comment' => '用户ID'],
            ],
            'indexes' => [
                ['Key_name' => 'userid', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'mid', 'Sub_part' => null],
                ['Key_name' => 'userid', 'Non_unique' => 0, 'Seq_in_index' => 2, 'Column_name' => 'userid', 'Sub_part' => null],
            ],
        ],
        $prefix . 'cron_config' => [
            'row_format' => 'Compact',
            'columns' => [
                'key' => ['Field' => 'key', 'Type' => 'varchar(32)', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => '', 'Extra' => '', 'Comment' => '键'],
            ],
            'indexes' => [
                ['Key_name' => 'key', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'key', 'Sub_part' => null],
            ],
        ],
        $prefix . 'user' => [
            'row_format' => 'Compact',
            'columns' => [
                'role_id' => ['Field' => 'role_id', 'Type' => 'tinyint(4) unsigned', 'Collation' => null, 'Null' => 'NO', 'Default' => '0', 'Extra' => '', 'Comment' => '对应角色ID'],
                'info'    => ['Field' => 'info', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => '信息'],
            ],
            'indexes' => [],
        ],
        $prefix . 'operation_log' => [
            'row_format' => 'Compact',
            'columns' => [
                'uid'      => ['Field' => 'uid', 'Type' => 'smallint(6)', 'Collation' => null, 'Null' => 'NO', 'Default' => '0', 'Extra' => '', 'Comment' => '操作帐号ID'],
                'params'   => ['Field' => 'params', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => '请求参数'],
                'response' => ['Field' => 'response', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => '响应结果'],
            ],
            'indexes' => [],
        ],
        $prefix . 'module' => [
            'row_format' => 'Compact',
            'columns' => [
                'module' => ['Field' => 'module', 'Type' => 'varchar(15)', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => '模块'],
            ],
            'indexes' => [
                ['Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'module', 'Sub_part' => null],
            ],
        ],
        $prefix . 'email_send_log' => [
            'row_format' => 'Compact',
            'columns' => [
                'content' => ['Field' => 'content', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => '发送内容'],
            ],
            'indexes' => [],
        ],
        $prefix . 'kv' => [
            'row_format' => 'Dynamic',
            'columns' => [
                'value' => ['Field' => 'value', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => ''],
            ],
            'indexes' => [],
        ],
        $prefix . 'queue_failed_jobs' => [
            'row_format' => 'Compact',
            'columns' => [
                'connection' => ['Field' => 'connection', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => ''],
                'queue'      => ['Field' => 'queue', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => ''],
                'payload'    => ['Field' => 'payload', 'Type' => 'longtext', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => ''],
                'exception'  => ['Field' => 'exception', 'Type' => 'longtext', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => ''],
            ],
            'indexes' => [],
        ],
        $prefix . 'downloader' => [
            'row_format' => 'Dynamic',
            'columns' => [
                'downloader_url' => ['Field' => 'downloader_url', 'Type' => 'text', 'Collation' => 'utf8mb4_general_ci', 'Null' => 'NO', 'Default' => null, 'Extra' => '', 'Comment' => '下载链接'],
            ],
            'indexes' => [],
        ],
    ];
}

function createMigrationWithFakeMysql(FakeMysqlMigrationAdapter $fakeAdapter): FixSchemaCompatibilityAndColumnWidths
{
    $prefixed = new TablePrefixAdapter($fakeAdapter);
    $migration = new FixSchemaCompatibilityAndColumnWidths('test', 20261229020000);
    $migration->setAdapter($prefixed);
    return $migration;
}

$exitCode = 0;
$origRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;

try {
    $tp6Root = dirname(__DIR__);

    // =========================================================================
    // 1. 基础 SQL 静态与 SqlHelper 词法切分验证
    // =========================================================================
    $cmsSql = (string) file_get_contents($tp6Root . '/app/install/data/cms.sql');
    $commonSql = (string) file_get_contents($tp6Root . '/app/common/install/Common.sql');
    $downloaderSql = (string) file_get_contents($tp6Root . '/app/downloader/install/Downloader.sql');

    // cms.sql 校验
    $cmsStmts = SqlHelper::splitSQL($cmsSql, 'ztb_');
    assertSchema(count($cmsStmts) > 10, 'cms.sql 应切分出多条语句');
    assertSchemaSame('SET FOREIGN_KEY_CHECKS=0', trim($cmsStmts[0]), 'cms.sql 首条语句应关闭 FOREIGN_KEY_CHECKS');
    assertSchemaSame('SET FOREIGN_KEY_CHECKS=1', trim($cmsStmts[count($cmsStmts) - 1]), 'cms.sql 末尾语句必须恢复 SET FOREIGN_KEY_CHECKS=1');

    assertSchema(strpos($cmsSql, 'PRIMARY KEY (`mid`,`userid`)') !== false, 'cms_admin_panel 必须定义 PRIMARY KEY (`mid`,`userid`)');
    assertSchema(strpos($cmsSql, 'UNIQUE KEY `userid` (`mid`,`userid`)') === false, 'cms_admin_panel 不应保留冗余 UNIQUE KEY `userid`');
    assertSchema(strpos($cmsSql, "`module` varchar(64) NOT NULL COMMENT '模块'") !== false, 'cms_module.module 应扩宽为 varchar(64)');
    assertSchema(strpos($cmsSql, "`uid` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '操作帐号ID'") !== false, 'cms_operation_log.uid 应为 int(10) unsigned NOT NULL DEFAULT 0');
    assertSchema(strpos($cmsSql, "`params` text COMMENT '请求参数'") !== false, 'cms_operation_log.params 应允许 NULL');
    assertSchema(strpos($cmsSql, "`response` text COMMENT '响应结果'") !== false, 'cms_operation_log.response 应允许 NULL');
    assertSchema(strpos($cmsSql, "`role_id` smallint(6) unsigned NOT NULL DEFAULT '0' COMMENT '对应角色ID'") !== false, 'cms_user.role_id 应扩宽为 smallint(6) unsigned');
    assertSchema(strpos($cmsSql, "`info` text COMMENT '信息'") !== false, 'cms_user.info 应允许 NULL');
    assertSchema(strpos($cmsSql, "`content` text COMMENT '发送内容'") !== false, 'cms_email_send_log.content 应允许 NULL');
    assertSchema(strpos($cmsSql, "`user_id` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '操作帐号ID'") !== false, 'cms_user_operate_log.user_id 应为 int(10) unsigned NOT NULL DEFAULT 0');
    assertSchema(strpos($cmsSql, "`ip` varchar(45) NOT NULL DEFAULT '' COMMENT 'IP'") !== false, 'cms_user_operate_log.ip 应扩宽为 varchar(45)');
    assertSchema(preg_match('/`value`\s+text\s*,/', $cmsSql) === 1, 'cms_kv.value 应允许 NULL');

    // Common.sql 校验
    assertSchema(strpos($commonSql, 'PRIMARY KEY (`key`)') !== false, 'cms_cron_config 必须定义 PRIMARY KEY (`key`)');
    assertSchema(strpos($commonSql, 'UNIQUE KEY `key` (`key`)') === false, 'cms_cron_config 不应保留冗余 UNIQUE KEY `key`');
    assertSchema(strpos($commonSql, "`upload_ip` varchar(45) NOT NULL DEFAULT '' COMMENT '上传ip'") !== false, 'cms_attachment.upload_ip 应扩宽为 varchar(45)');
    assertSchema(
        preg_match('/CREATE TABLE `cms_attachment`.*?ROW_FORMAT=DYNAMIC\s+COMMENT=\'附件表\'/s', $commonSql) === 1,
        'cms_attachment 必须声明 ROW_FORMAT=DYNAMIC'
    );
    assertSchema(
        preg_match('/CREATE TABLE `cms_queue_failed_jobs`\s*\(\s*`id`[^;]+`connection`\s+text,\s*`queue`\s+text,\s*`payload`\s+longtext,\s*`exception`\s+longtext,/s', $commonSql) === 1,
        'cms_queue_failed_jobs 的 TEXT/LONGTEXT 列应允许 NULL'
    );
    assertSchema(
        strpos($commonSql, "`connection` text NOT NULL COMMENT '队列连接名'") !== false,
        'cms_queue_monitor.connection 应保持原有 text NOT NULL 契约不回归'
    );

    // Downloader.sql 校验
    assertSchema(strpos($downloaderSql, 'CREATE TABLE IF NOT EXISTS `cms_downloader`') !== false, 'Downloader.sql 必须使用 CREATE TABLE IF NOT EXISTS');
    assertSchema(strpos($downloaderSql, "`downloader_url` text COMMENT '下载链接'") !== false, 'cms_downloader.downloader_url 应允许 NULL');
    assertSchema(strpos($downloaderSql, 'INSERT IGNORE INTO `cms_config`') !== false, 'Downloader.sql 必须使用 INSERT IGNORE INTO `cms_config`');
    $dlStmts = SqlHelper::splitSQL($downloaderSql, 'ztb_');
    assertSchemaSame(2, count($dlStmts), 'Downloader.sql 应精确切分为 2 条幂等语句');
    assertSchema(strpos($dlStmts[0], 'CREATE TABLE IF NOT EXISTS `ztb_downloader`') === 0, 'Downloader.sql 第 1 条应替换表前缀');
    assertSchema(strpos($dlStmts[1], 'INSERT IGNORE INTO `ztb_config`') === 0, 'Downloader.sql 第 2 条应替换表前缀');

    // =========================================================================
    // 2. 业务代码联动验证（SQLite 内存库，关闭文件日志以兼容只读沙箱）
    // =========================================================================
    $app = new App($tp6Root);
    $app->initialize();
    Config::set([
        'default'  => 'null_test',
        'channels' => [
            'null_test' => [
                'type' => 'test',
            ],
        ],
    ], 'log');

    Config::set([
        'default'         => 'schema_fix_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'schema_fix_test' => [
                'type'            => 'sqlite',
                'database'        => ':memory:',
                'prefix'          => '',
                'fields_strict'   => true,
                'trigger_sql'     => false,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE attachment (
        aid INTEGER PRIMARY KEY AUTOINCREMENT,
        driver VARCHAR(32) DEFAULT "Local",
        group_id INTEGER DEFAULT 0,
        module VARCHAR(64) NOT NULL DEFAULT "",
        filename VARCHAR(256) NOT NULL DEFAULT "",
        filepath VARCHAR(256) NOT NULL DEFAULT "",
        fileurl VARCHAR(256) DEFAULT "",
        filethumb VARCHAR(256) DEFAULT "",
        filesize INTEGER NOT NULL DEFAULT 0,
        fileext VARCHAR(16) NOT NULL DEFAULT "",
        is_private INTEGER DEFAULT 0,
        upload_ip VARCHAR(45) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER DEFAULT 0,
        delete_time INTEGER DEFAULT 0,
        user_type VARCHAR(32) DEFAULT NULL,
        user_id VARCHAR(16) DEFAULT NULL,
        hash VARCHAR(64) DEFAULT ""
    )');

    Db::execute('CREATE TABLE cron_config (
        `key` VARCHAR(32) PRIMARY KEY,
        value VARCHAR(256) NOT NULL DEFAULT "",
        title VARCHAR(32) NOT NULL DEFAULT "",
        descrption VARCHAR(32) NOT NULL DEFAULT ""
    )');

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(50) NOT NULL DEFAULT "",
        password CHAR(32) NOT NULL DEFAULT "",
        bind_account VARCHAR(50) NOT NULL DEFAULT "",
        last_login_time INTEGER NOT NULL DEFAULT 0,
        last_login_ip VARCHAR(45) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        email VARCHAR(50) NOT NULL DEFAULT "",
        remark VARCHAR(255) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        role_id INTEGER NOT NULL DEFAULT 1,
        info TEXT NULL,
        avatar VARCHAR(256) NOT NULL DEFAULT "",
        phone VARCHAR(32) NOT NULL DEFAULT ""
    )');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(128) NOT NULL UNIQUE,
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT NULL
    )');

    // 2a. DownloaderService::syncDownloadedAttachment 完整保留 45 字节 IPv6，超长截断至 45 字节
    $syncMethod = new ReflectionMethod(DownloaderService::class, 'syncDownloadedAttachment');
    $syncMethod->setAccessible(true);

    $ipv6Max = '0000:0000:0000:0000:0000:ffff:192.168.100.228';
    assertSchemaSame(45, strlen($ipv6Max), 'IPv4-mapped IPv6 测试样例应为 45 字节');
    $_SERVER['REMOTE_ADDR'] = $ipv6Max;
    $app->request->withServer($_SERVER);
    $syncMethod->invoke(null, [
        'module'     => 'downloader',
        'file_name'  => 'ipv6-test.png',
        'file_path'  => '/uploads/ipv6-test.png',
        'file_url'   => 'https://example.com/uploads/ipv6-test.png',
        'file_thumb' => '',
        'file_size'  => 123,
        'file_ext'   => 'png',
        'file_hash'  => 'hash_ipv6_45',
    ]);
    $attIpv6 = Db::name('attachment')->where('hash', 'hash_ipv6_45')->find();
    assertSchemaSame($ipv6Max, (string) ($attIpv6['upload_ip'] ?? ''), 'DownloaderService 必须完整保存 45 字节 IPv6 而不截断为 16 字节');

    $overLongIp = str_repeat('a', 60);
    $_SERVER['REMOTE_ADDR'] = $overLongIp;
    $app->request->withServer($_SERVER);
    $syncMethod->invoke(null, [
        'module'     => 'downloader',
        'file_name'  => 'overlong-ip.png',
        'file_path'  => '/uploads/overlong-ip.png',
        'file_url'   => 'https://example.com/uploads/overlong-ip.png',
        'file_thumb' => '',
        'file_size'  => 456,
        'file_ext'   => 'png',
        'file_hash'  => 'hash_overlong_60',
    ]);
    $attOver = Db::name('attachment')->where('hash', 'hash_overlong_60')->find();
    assertSchemaSame(45, strlen((string) ($attOver['upload_ip'] ?? '')), '超长 IP 字符串应被安全截断至 45 字节');

    // 2b. CronConfigModel 主键 key 语义验证
    $cronCfgProto = new CronConfigModel();
    assertSchemaSame('key', $cronCfgProto->getPk(), 'CronConfigModel::$pk 必须为 key');
    $createdCfg = CronConfigModel::create([
        'key'        => CronConfigModel::KEY_ENABLE_CRON,
        'value'      => '1',
        'title'      => '是否启用',
        'descrption' => '1启动 0停止',
    ]);
    assertSchemaSame(CronConfigModel::KEY_ENABLE_CRON, $createdCfg->key, 'CronConfigModel::create 不应覆盖字符串主键 key');
    CronConfigModel::create([
        'key'        => CronConfigModel::KEY_ENABLE_SECRET_KEY,
        'value'      => 'init_secret',
        'title'      => '私钥',
        'descrption' => '',
    ]);
    $foundCfg = CronConfigModel::find(CronConfigModel::KEY_ENABLE_SECRET_KEY);
    assertSchema($foundCfg instanceof CronConfigModel && $foundCfg->value === 'init_secret', 'CronConfigModel::find(key) 应精确查出记录');
    $foundCfg->value = 'updated_secret';
    assertSchemaSame(true, $foundCfg->save(), 'CronConfigModel 单行 save() 应成功');
    assertSchemaSame('updated_secret', CronConfigModel::find(CronConfigModel::KEY_ENABLE_SECRET_KEY)->value, '目标配置项应更新');
    assertSchemaSame('1', CronConfigModel::find(CronConfigModel::KEY_ENABLE_CRON)->value, '其他配置项绝不可被误改');

    // 2c. AdminUserService::checkUserPassword 对 NULL info 安全兜底为空串
    $verify = 'abc123';
    Db::name('user')->insert([
        'username' => 'null_info_admin',
        'nickname' => '测试管理员',
        'password' => PasswordHelper::hashPassword('Secret@123', $verify),
        'verify'   => $verify,
        'status'   => 1,
        'role_id'  => 300,
        'info'     => null,
    ]);
    $pwRes = AdminUserService::getInstance()->checkUserPassword('null_info_admin', 'Secret@123');
    assertSchema(!empty($pwRes['status']), '校验有效管理员密码应成功');
    assertSchemaSame('', $pwRes['data']['info'], 'user.info 为 NULL 时应兜底为空字符串');
    assertSchemaSame(300, (int) $pwRes['data']['role_id'], '大于 255 的 role_id 应能正常读取');

    // 2d. Downloader.sql 配置幂等写入验证（重复执行不报错、不重复插入、不覆盖用户已改配置）
    $dlConfigInsert = $dlStmts[1];
    $sqliteInsertIgnore = preg_replace('/^INSERT\s+IGNORE\s+INTO\s+`ztb_config`/i', 'INSERT OR IGNORE INTO `config`', $dlConfigInsert);
    Db::execute($sqliteInsertIgnore);
    assertSchemaSame(4, (int) Db::name('config')->count(), '首次执行应写入 4 条 downloader 配置');
    Db::name('config')->where('varname', 'downloader_timeout')->update(['value' => '999']);
    Db::execute($sqliteInsertIgnore);
    assertSchemaSame(4, (int) Db::name('config')->count(), '重复执行 INSERT IGNORE 不应产生重复配置行');
    assertSchemaSame('999', (string) Db::name('config')->where('varname', 'downloader_timeout')->value('value'), '重复安装绝不可覆盖用户已修改的配置值');

    // =========================================================================
    // 3. 幂等迁移 FixSchemaCompatibilityAndColumnWidths 全场景验证
    // =========================================================================

    // 3a. 存量老库完整 up() + 幂等重入 + MySQL 8.0 无显示宽度与无旧 InnoDB 变量兼容
    $fakeA = new FakeMysqlMigrationAdapter(['table_prefix' => 'ztb_']);
    $fakeA->tables = buildLegacySchemaTables('ztb_');
    $migA = createMigrationWithFakeMysql($fakeA);
    $migA->up();

    assertSchemaSame(11, count($fakeA->executedSql), '11 张老表应合并为 11 条单表 ALTER TABLE 语句');
    assertSchema(
        strpos($fakeA->executedSql[0], "ALTER TABLE `ztb_user_operate_log` MODIFY COLUMN `user_id` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '操作帐号ID', MODIFY COLUMN `ip` varchar(45) NOT NULL DEFAULT '' COMMENT 'IP'") === 0,
        'user_operate_log 应合并升级 user_id 与 ip'
    );
    assertSchema(
        strpos($fakeA->executedSql[1], "ALTER TABLE `ztb_attachment` ROW_FORMAT=DYNAMIC, MODIFY COLUMN `upload_ip` varchar(45) NOT NULL DEFAULT '' COMMENT '上传ip'") === 0,
        'attachment 必须先声明 ROW_FORMAT=DYNAMIC 再修改 upload_ip'
    );
    assertSchema(
        strpos($fakeA->executedSql[2], 'ALTER TABLE `ztb_admin_panel` DROP INDEX `userid`, ADD PRIMARY KEY (`mid`, `userid`)') === 0,
        'admin_panel 必须单条 ALTER 原子移除冗余 UNIQUE KEY 并添加 PRIMARY KEY'
    );
    assertSchema(
        strpos($fakeA->executedSql[3], 'ALTER TABLE `ztb_cron_config` DROP INDEX `key`, ADD PRIMARY KEY (`key`)') === 0,
        'cron_config 必须单条 ALTER 原子移除冗余 UNIQUE KEY 并添加 PRIMARY KEY'
    );
    assertSchema(
        strpos($fakeA->executedSql[4], "ALTER TABLE `ztb_user` MODIFY COLUMN `role_id` smallint(6) unsigned NOT NULL DEFAULT '0' COMMENT '对应角色ID', MODIFY COLUMN `info` text NULL COMMENT '信息'") === 0,
        'user 应合并升级 role_id 与 info'
    );
    assertSchema(
        strpos($fakeA->executedSql[5], "ALTER TABLE `ztb_operation_log` MODIFY COLUMN `uid` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '操作帐号ID', MODIFY COLUMN `params` text NULL COMMENT '请求参数', MODIFY COLUMN `response` text NULL COMMENT '响应结果'") === 0,
        'operation_log 应合并升级 uid/params/response'
    );
    assertSchema(
        strpos($fakeA->executedSql[6], "ALTER TABLE `ztb_module` MODIFY COLUMN `module` varchar(64) NOT NULL COMMENT '模块'") === 0,
        'module.module 应扩宽为 varchar(64)'
    );
    assertSchema(
        strpos($fakeA->executedSql[9], 'ALTER TABLE `ztb_queue_failed_jobs` MODIFY COLUMN `connection` text NULL, MODIFY COLUMN `queue` text NULL, MODIFY COLUMN `payload` longtext NULL, MODIFY COLUMN `exception` longtext NULL') === 0,
        'queue_failed_jobs 应保留 text/longtext 并将四列转为 NULL'
    );

    // 幂等重入：第二次执行 up() 应产生 0 条 DDL
    $fakeA->executedSql = [];
    $migA->up();
    assertSchemaSame([], $fakeA->executedSql, '第二次执行 up() 必须完全幂等（0 条 DDL）');

    // MySQL 8.0 兼容：无整数显示宽度 + 无 innodb_file_format / innodb_large_prefix
    $fakeMysql8 = new FakeMysqlMigrationAdapter(['table_prefix' => 'ztb_']);
    $fakeMysql8->tables = buildLegacySchemaTables('ztb_');
    $fakeMysql8->systemVariables['innodb_file_format'] = null;
    $fakeMysql8->systemVariables['innodb_large_prefix'] = null;
    $migMysql8 = createMigrationWithFakeMysql($fakeMysql8);
    $migMysql8->up();
    assertSchemaSame(11, count($fakeMysql8->executedSql), 'MySQL 8.0 移除旧 InnoDB 变量时 up() 应平滑通过');

    $fakeMysql8->tables['ztb_user_operate_log']['columns']['user_id']['Type'] = 'int unsigned';
    $fakeMysql8->tables['ztb_operation_log']['columns']['uid']['Type'] = 'int unsigned';
    $fakeMysql8->tables['ztb_user']['columns']['role_id']['Type'] = 'smallint unsigned';
    $fakeMysql8->executedSql = [];
    $migMysql8->up();
    assertSchemaSame([], $fakeMysql8->executedSql, 'MySQL 8.0 无整数显示宽度元数据下 up() 必须保持幂等（0 条 DDL）');

    // 3b. 人工扩宽列（含 CHAR(64)、VARCHAR(100)、BIGINT UNSIGNED、INT UNSIGNED、VARCHAR(128)、可空扩宽主键列）完整 up() -> down() 往返绝不缩窄
    $fakeCustom = new FakeMysqlMigrationAdapter(['table_prefix' => 'ztb_']);
    $fakeCustom->tables = buildLegacySchemaTables('ztb_');
    unset($fakeCustom->tables['ztb_downloader']);
    $fakeCustom->tables['ztb_user_operate_log']['columns']['ip']['Type'] = 'char(64)';
    $fakeCustom->tables['ztb_attachment']['columns']['upload_ip']['Type'] = 'varchar(100)';
    $fakeCustom->tables['ztb_operation_log']['columns']['uid']['Type'] = 'bigint unsigned';
    $fakeCustom->tables['ztb_user']['columns']['role_id']['Type'] = 'int unsigned';
    $fakeCustom->tables['ztb_module']['columns']['module']['Type'] = 'varchar(128)';
    $fakeCustom->tables['ztb_email_send_log']['columns']['content']['Type'] = 'longtext';
    // 可空且人工扩宽的主键列
    $fakeCustom->tables['ztb_cron_config']['columns']['key'] = [
        'Field' => 'key', 'Type' => 'varchar(64)', 'Collation' => 'utf8mb4_unicode_ci', 'Null' => 'YES', 'Default' => '', 'Extra' => '', 'Comment' => '自定义键',
    ];
    $fakeCustom->tables['ztb_admin_panel']['columns']['mid'] = [
        'Field' => 'mid', 'Type' => 'bigint unsigned', 'Collation' => null, 'Null' => 'YES', 'Default' => '0', 'Extra' => '', 'Comment' => '大菜单ID',
    ];
    $fakeCustom->tables['ztb_admin_panel']['columns']['userid'] = [
        'Field' => 'userid', 'Type' => 'int unsigned', 'Collation' => null, 'Null' => 'YES', 'Default' => '0', 'Extra' => '', 'Comment' => '大用户ID',
    ];

    $migCustom = createMigrationWithFakeMysql($fakeCustom);
    $migCustom->up();

    $joinedCustomUp = implode("\n", $fakeCustom->executedSql);
    assertSchema(strpos($joinedCustomUp, 'ztb_downloader') === false, '未安装 downloader 表时应安全跳过');
    assertSchema(
        strpos($joinedCustomUp, "MODIFY COLUMN `ip` varchar(64) NOT NULL DEFAULT '' COMMENT 'IP'") !== false,
        '人工扩宽为 char(64) 的 ip 升级为 varchar 时必须保留 64 字符容量而不缩窄为 45'
    );
    assertSchema(strpos($joinedCustomUp, '`upload_ip`') === false, '人工扩宽为 varchar(100) 的 upload_ip 不得被修改或缩窄');
    assertSchema(strpos($joinedCustomUp, '`uid` int(10)') === false, '人工扩宽为 bigint unsigned 的 uid 不得被缩窄回 int(10)');
    assertSchema(strpos($joinedCustomUp, '`role_id` smallint') === false, '人工扩宽为 int unsigned 的 role_id 不得被缩窄回 smallint');
    assertSchema(strpos($joinedCustomUp, '`module` varchar(64)') === false, '人工扩宽为 varchar(128) 的 module 不得被缩窄回 varchar(64)');
    assertSchema(
        strpos($joinedCustomUp, "MODIFY COLUMN `key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '自定义键'") !== false,
        '可空人工扩宽主键列 cron_config.key 必须保留 varchar(64) 与原排序规则而不被缩窄为 varchar(32)'
    );
    assertSchema(
        strpos($joinedCustomUp, "MODIFY COLUMN `mid` bigint unsigned NOT NULL DEFAULT '0' COMMENT '大菜单ID'") !== false
            && strpos($joinedCustomUp, "MODIFY COLUMN `userid` int unsigned NOT NULL DEFAULT '0' COMMENT '大用户ID'") !== false,
        '可空人工扩宽主键列 admin_panel.mid/userid 必须保留 bigint/int unsigned 而不被缩窄为 mediumint'
    );
    assertSchema(
        strpos($joinedCustomUp, "ALTER TABLE `ztb_email_send_log` MODIFY COLUMN `content` longtext NULL COMMENT '发送内容'") !== false,
        '人工扩宽为 longtext 的 content 转为可空时应保留 longtext 不降级为 text'
    );

    // 关键回归：对人工扩宽场景继续执行 down()，所有更宽的自定义字段都不得被缩回旧窄宽度！
    $fakeCustom->executedSql = [];
    $migCustom->down();
    $joinedCustomDown = implode("\n", $fakeCustom->executedSql);
    assertSchema(strpos($joinedCustomDown, '`upload_ip`') === false, 'down() 绝不可将人工扩宽的 upload_ip varchar(100) 缩回 varchar(16)');
    assertSchema(strpos($joinedCustomDown, '`ip`') === false, 'down() 绝不可将由 char(64) 升级的 ip varchar(64) 缩回 char(20)');
    assertSchema(strpos($joinedCustomDown, '`uid`') === false, 'down() 绝不可将人工扩宽的 uid bigint unsigned 缩回 smallint(6)');
    assertSchema(strpos($joinedCustomDown, '`role_id`') === false, 'down() 绝不可将人工扩宽的 role_id int unsigned 缩回 tinyint(4)');
    assertSchema(strpos($joinedCustomDown, '`module`') === false, 'down() 绝不可将人工扩宽的 module varchar(128) 缩回 varchar(15)');
    assertSchemaSame('varchar(100)', $fakeCustom->tables['ztb_attachment']['columns']['upload_ip']['Type'], '往返后 upload_ip 仍为 varchar(100)');
    assertSchemaSame('bigint unsigned', $fakeCustom->tables['ztb_operation_log']['columns']['uid']['Type'], '往返后 uid 仍为 bigint unsigned');
    assertSchemaSame('varchar(128)', $fakeCustom->tables['ztb_module']['columns']['module']['Type'], '往返后 module 仍为 varchar(128)');

    // 3c. up() Pre-flight 门禁：负数 uid / 重复主键 / 非法列类型 / MySQL 5.6 不支持 DYNAMIC 配置 -> 0 条 DDL 执行
    $upGuardCases = [
        '负数 uid' => [
            'setup'  => static function (FakeMysqlMigrationAdapter $f): void {
                $f->countOverrides['`ztb_operation_log` WHERE `uid` < 0'] = 3;
            },
            'expect' => 'uid < 0',
        ],
        'admin_panel 重复主键' => [
            'setup'  => static function (FakeMysqlMigrationAdapter $f): void {
                $f->countOverrides['FROM `ztb_admin_panel` GROUP BY `mid`, `userid`'] = 2;
            },
            'expect' => '重复主键记录',
        ],
        '非字符类型 ip' => [
            'setup'  => static function (FakeMysqlMigrationAdapter $f): void {
                $f->tables['ztb_user_operate_log']['columns']['ip']['Type'] = 'varbinary(16)';
            },
            'expect' => '非 CHAR/VARCHAR 类型',
        ],
        'MySQL 5.6 Antelope + large_prefix=OFF' => [
            'setup'  => static function (FakeMysqlMigrationAdapter $f): void {
                $f->systemVariables['innodb_file_format'] = 'Antelope';
                $f->systemVariables['innodb_large_prefix'] = 'OFF';
            },
            'expect' => 'innodb_file_format=Antelope',
        ],
        'innodb_file_per_table=OFF' => [
            'setup'  => static function (FakeMysqlMigrationAdapter $f): void {
                $f->systemVariables['innodb_file_per_table'] = 'OFF';
            },
            'expect' => 'innodb_file_per_table=OFF',
        ],
    ];
    foreach ($upGuardCases as $caseName => $cfg) {
        $fakeUpGuard = new FakeMysqlMigrationAdapter(['table_prefix' => 'ztb_']);
        $fakeUpGuard->tables = buildLegacySchemaTables('ztb_');
        ($cfg['setup'])($fakeUpGuard);
        $migUpGuard = createMigrationWithFakeMysql($fakeUpGuard);

        $blocked = false;
        try {
            $migUpGuard->up();
        } catch (RuntimeException $e) {
            $blocked = strpos($e->getMessage(), $cfg['expect']) !== false;
        }
        assertSchema($blocked, "up() Pre-flight 场景 [{$caseName}] 必须抛出包含 {$cfg['expect']} 的异常");
        assertSchemaSame([], $fakeUpGuard->executedSql, "up() Pre-flight 场景 [{$caseName}] 失败时必须 0 条 DDL 被执行");
    }

    // 3d. 标准老库 down() 无损回滚 + 幂等 + 不回退 attachment.ROW_FORMAT
    $fakeA->executedSql = [];
    $fakeA->systemVariables['sql_require_primary_key'] = null; // 模拟 MySQL 5.6/5.7 无该系统变量
    $migA->down();

    assertSchemaSame(11, count($fakeA->executedSql), 'down() 应逐表还原 11 张表');
    $joinedDown = implode("\n", $fakeA->executedSql);
    assertSchema(
        strpos($joinedDown, 'ALTER TABLE `ztb_admin_panel` DROP PRIMARY KEY, ADD UNIQUE KEY `userid` (`mid`, `userid`)') !== false,
        'down() 应将 admin_panel 主键还原为 UNIQUE KEY'
    );
    assertSchema(
        strpos($joinedDown, 'ALTER TABLE `ztb_cron_config` DROP PRIMARY KEY, ADD UNIQUE KEY `key` (`key`)') !== false,
        'down() 应将 cron_config 主键还原为 UNIQUE KEY'
    );
    assertSchema(strpos($joinedDown, 'ROW_FORMAT=COMPACT') === false, 'down() 不得将 attachment 回退为 ROW_FORMAT=COMPACT');
    assertSchemaSame('Dynamic', $fakeA->tables['ztb_attachment']['row_format'], 'down() 后 attachment 应保留 Dynamic 行格式');

    // 二次 down() 幂等
    $fakeA->executedSql = [];
    $migA->down();
    assertSchemaSame([], $fakeA->executedSql, '第二次执行 down() 必须幂等（0 条 DDL）');

    // 3e. down() 有损回滚、sql_require_primary_key=ON 与系统变量查询异常全量前置门禁（均须 0 条 DDL 执行）
    $downGuardCases = [
        'IPv6 超长 upload_ip' => [
            'override' => ['`ztb_attachment` WHERE CHAR_LENGTH(`upload_ip`) > 16' => 1],
            'reqPk'    => '0',
            'expect'   => 'upload_ip',
        ],
        'role_id > 255' => [
            'override' => ['`ztb_user` WHERE `role_id` > 255' => 2],
            'reqPk'    => '0',
            'expect'   => 'role_id',
        ],
        'user.info IS NULL' => [
            'override' => ['`ztb_user` WHERE `info` IS NULL' => 5],
            'reqPk'    => '0',
            'expect'   => 'info 为 NULL',
        ],
        'module 长度 > 15' => [
            'override' => ['`ztb_module` WHERE CHAR_LENGTH(`module`) > 15' => 1],
            'reqPk'    => '0',
            'expect'   => 'module 记录',
        ],
        'sql_require_primary_key=ON' => [
            'override' => [],
            'reqPk'    => '1',
            'expect'   => 'sql_require_primary_key=ON',
        ],
        '系统变量查询遇到连接/权限异常不误判为关闭' => [
            'override' => [],
            'reqPk'    => new RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'),
            'expect'   => 'MySQL server has gone away',
        ],
    ];
    foreach ($downGuardCases as $caseName => $cfg) {
        $fakeGuard = new FakeMysqlMigrationAdapter(['table_prefix' => 'ztb_']);
        $fakeGuard->tables = buildLegacySchemaTables('ztb_');
        $migGuard = createMigrationWithFakeMysql($fakeGuard);
        $migGuard->up();
        $fakeGuard->executedSql = [];
        $fakeGuard->countOverrides = $cfg['override'];
        $fakeGuard->systemVariables['sql_require_primary_key'] = $cfg['reqPk'];

        $blocked = false;
        try {
            $migGuard->down();
        } catch (RuntimeException $e) {
            $blocked = strpos($e->getMessage(), $cfg['expect']) !== false;
        }
        assertSchema($blocked, "场景 [{$caseName}] down() 必须抛出包含 {$cfg['expect']} 的异常");
        assertSchemaSame([], $fakeGuard->executedSql, "场景 [{$caseName}] 被拒绝回滚时绝不能执行任何部分 DDL");
    }

    // 3f. 非 MySQL 驱动拒绝执行
    $sqliteAdapter = new TablePrefixAdapter(new SQLiteAdapter([
        'adapter'      => 'sqlite',
        'memory'       => true,
        'table_prefix' => 'ztb_',
    ]));
    $sqliteAdapter->connect();
    $migSqlite = new FixSchemaCompatibilityAndColumnWidths('test', 20261229020000);
    $migSqlite->setAdapter($sqliteAdapter);
    $blockedSqlite = false;
    try {
        $migSqlite->up();
    } catch (RuntimeException $e) {
        $blockedSqlite = strpos($e->getMessage(), '仅支持 MySQL/MariaDB') !== false;
    }
    assertSchema($blockedSqlite, '非 MySQL 驱动下应抛出清晰异常');

    echo "ALL TESTS PASSED: database_schema_compatibility_and_migration_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    if ($origRemoteAddr === null) {
        unset($_SERVER['REMOTE_ADDR']);
    } else {
        $_SERVER['REMOTE_ADDR'] = $origRemoteAddr;
    }
    restore_error_handler();
}

exit($exitCode);
