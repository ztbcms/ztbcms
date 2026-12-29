<?php

use Phinx\Db\Adapter\AdapterInterface;
use Phinx\Db\Adapter\AdapterWrapper;
use Phinx\Db\Adapter\TablePrefixAdapter;
use think\migration\Migrator;

/**
 * 修复存量库表结构兼容性与字段宽度问题（对应 Issue #216）：
 * 1. IPv6 扩容：user_operate_log.ip 与 attachment.upload_ip 扩宽至 varchar(45)；
 * 2. MySQL 5.6 索引键长兼容：为 attachment 表设置 ROW_FORMAT=DYNAMIC；
 * 3. 无主键表补齐主键：为 admin_panel 与 cron_config 增设 PRIMARY KEY（原子替换冗余 UNIQUE KEY）；
 * 4. 关联列对齐扩容：user.role_id -> smallint(6) unsigned；operation_log.uid 与 user_operate_log.user_id -> int(10) unsigned；module.module -> varchar(64)；
 * 5. Strict Mode 兼容：将 operation_log / user / email_send_log / kv / queue_failed_jobs / downloader 中多处 TEXT/LONGTEXT NOT NULL 调整为可空。
 *
 * 特点：
 * - up() / down() 均采用「全量 Pre-flight 校验 → 同表合并单条 ALTER TABLE」策略，幂等可重入；
 * - up() 绝不缩窄已被人工扩宽的列，且在转换 UNSIGNED / PRIMARY KEY 前先校验无负数、NULL 或重复键；
 * - down() 绝不执行有损回滚（检测到超长/越界/NULL 数据或 sql_require_primary_key=ON 时在任何 DDL 执行前整体拒绝）。
 */
class FixSchemaCompatibilityAndColumnWidths extends Migrator
{
    /**
     * 整数类型容量等级（用于比较与防缩窄）
     */
    private const INT_TYPE_RANK = [
        'tinyint'   => 1,
        'smallint'  => 2,
        'mediumint' => 3,
        'int'       => 4,
        'integer'   => 4,
        'bigint'    => 5,
    ];

    /**
     * 整数类型名到标准 DDL 声明的映射（用于保留已被人工扩宽的更大类型）
     */
    private const INT_TYPE_DECL = [
        'tinyint'   => 'tinyint(4)',
        'smallint'  => 'smallint(6)',
        'mediumint' => 'mediumint(8)',
        'int'       => 'int(10)',
        'integer'   => 'int(10)',
        'bigint'    => 'bigint(20)',
    ];

    /**
     * 文本类型集合
     */
    private const TEXT_TYPES = ['tinytext', 'text', 'mediumtext', 'longtext'];

    /**
     * 需要兼容 Strict Mode 调整为可空的 TEXT/LONGTEXT 字段定义
     * 格式：[logical_table => [column => ['default_type' => ..., 'comment' => ...]]]
     */
    private const NULLABLE_TEXT_COLUMNS = [
        'operation_log' => [
            'params'   => ['default_type' => 'text', 'comment' => '请求参数'],
            'response' => ['default_type' => 'text', 'comment' => '响应结果'],
        ],
        'user' => [
            'info' => ['default_type' => 'text', 'comment' => '信息'],
        ],
        'email_send_log' => [
            'content' => ['default_type' => 'text', 'comment' => '发送内容'],
        ],
        'kv' => [
            'value' => ['default_type' => 'text', 'comment' => ''],
        ],
        'queue_failed_jobs' => [
            'connection' => ['default_type' => 'text', 'comment' => ''],
            'queue'      => ['default_type' => 'text', 'comment' => ''],
            'payload'    => ['default_type' => 'longtext', 'comment' => ''],
            'exception'  => ['default_type' => 'longtext', 'comment' => ''],
        ],
        'downloader' => [
            'downloader_url' => ['default_type' => 'text', 'comment' => '下载链接'],
        ],
    ];

    /**
     * 需要补齐主键的无主键表配置
     */
    private const PRIMARY_KEY_TARGETS = [
        'admin_panel' => [
            'columns'     => ['mid', 'userid'],
            'unique_name' => 'userid',
            'column_defs' => [
                'mid'    => "mediumint(8) unsigned NOT NULL DEFAULT '0' COMMENT '菜单ID'",
                'userid' => "mediumint(8) unsigned NOT NULL DEFAULT '0' COMMENT '用户ID'",
            ],
        ],
        'cron_config' => [
            'columns'     => ['key'],
            'unique_name' => 'key',
            'column_defs' => [
                'key' => "varchar(32) NOT NULL DEFAULT '' COMMENT '键'",
            ],
        ],
    ];

    /**
     * 执行幂等升级迁移
     *
     * @return void
     */
    public function up()
    {
        $this->assertMysqlAdapter();

        $preflightErrors = [];
        $alterStatements = [];

        // 1. user_operate_log: user_id -> int(10) unsigned NOT NULL DEFAULT '0', ip -> varchar(45) NOT NULL DEFAULT ''
        if ($this->hasTable('user_operate_log')) {
            $physicalTable = $this->resolvePhysicalTableName('user_operate_log');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['user_id'])) {
                $clause = $this->planUnsignedIntUpgrade(
                    $physicalTable,
                    'user_id',
                    $columns['user_id'],
                    'int',
                    '操作帐号ID',
                    $preflightErrors
                );
                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            }
            if (isset($columns['ip'])) {
                $clause = $this->planVarcharUpgrade(
                    $physicalTable,
                    'ip',
                    $columns['ip'],
                    45,
                    true,
                    'IP',
                    $preflightErrors
                );
                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            }

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 2. attachment: ROW_FORMAT=DYNAMIC + upload_ip -> varchar(45) NOT NULL DEFAULT ''
        if ($this->hasTable('attachment')) {
            $physicalTable = $this->resolvePhysicalTableName('attachment');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            $rowFormat = $this->fetchTableRowFormat($physicalTable);
            if ($rowFormat === null || strtolower($rowFormat) !== 'dynamic') {
                // ROW_FORMAT=DYNAMIC 置于最前，确保 MySQL 5.6 重建索引时立即可容纳超 767B 组合索引
                $clauses[] = 'ROW_FORMAT=DYNAMIC';
            }

            if (isset($columns['upload_ip'])) {
                $clause = $this->planVarcharUpgrade(
                    $physicalTable,
                    'upload_ip',
                    $columns['upload_ip'],
                    45,
                    true,
                    '上传ip',
                    $preflightErrors
                );
                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            }

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 3. admin_panel & cron_config: 补齐 PRIMARY KEY（原子替换冗余 UNIQUE KEY）
        foreach (self::PRIMARY_KEY_TARGETS as $logicalTable => $pkConfig) {
            if (!$this->hasTable($logicalTable)) {
                continue;
            }
            $physicalTable = $this->resolvePhysicalTableName($logicalTable);
            $columns = $this->fetchTableColumns($physicalTable);
            $indexes = $this->fetchTableIndexes($physicalTable);
            $clauses = $this->planAddPrimaryKey(
                $physicalTable,
                $columns,
                $indexes,
                $pkConfig['columns'],
                $pkConfig['column_defs'],
                $preflightErrors
            );
            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 4. user: role_id -> smallint(6) unsigned NOT NULL DEFAULT '0', info -> text NULL
        if ($this->hasTable('user')) {
            $physicalTable = $this->resolvePhysicalTableName('user');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['role_id'])) {
                $clause = $this->planUnsignedIntUpgrade(
                    $physicalTable,
                    'role_id',
                    $columns['role_id'],
                    'smallint',
                    '对应角色ID',
                    $preflightErrors
                );
                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            }
            $clauses = array_merge($clauses, $this->planNullableTextUpgrades('user', $columns));

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 5. operation_log: uid -> int(10) unsigned NOT NULL DEFAULT '0', params/response -> text NULL
        if ($this->hasTable('operation_log')) {
            $physicalTable = $this->resolvePhysicalTableName('operation_log');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['uid'])) {
                $clause = $this->planUnsignedIntUpgrade(
                    $physicalTable,
                    'uid',
                    $columns['uid'],
                    'int',
                    '操作帐号ID',
                    $preflightErrors
                );
                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            }
            $clauses = array_merge($clauses, $this->planNullableTextUpgrades('operation_log', $columns));

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 6. module: module -> varchar(64) NOT NULL
        if ($this->hasTable('module')) {
            $physicalTable = $this->resolvePhysicalTableName('module');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['module'])) {
                $clause = $this->planVarcharUpgrade(
                    $physicalTable,
                    'module',
                    $columns['module'],
                    64,
                    false,
                    '模块',
                    $preflightErrors
                );
                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            }

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 7. 其余仅需 TEXT/LONGTEXT 可空化的表
        foreach (['email_send_log', 'kv', 'queue_failed_jobs', 'downloader'] as $logicalTable) {
            if (!$this->hasTable($logicalTable)) {
                continue;
            }
            $physicalTable = $this->resolvePhysicalTableName($logicalTable);
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = $this->planNullableTextUpgrades($logicalTable, $columns);
            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 全量 Pre-flight 门禁：任一表存在阻塞数据时，在执行任何 DDL 前整体终止
        if (!empty($preflightErrors)) {
            throw new \RuntimeException(
                "升级迁移前置数据校验未通过，未执行任何表结构变更：\n- " . implode("\n- ", $preflightErrors)
            );
        }

        foreach ($alterStatements as $sql) {
            $this->execute($sql);
        }
    }

    /**
     * 安全回滚迁移（先全量校验绝无有损数据与 sql_require_primary_key 冲突后再执行 DDL）
     *
     * 注：attachment 表保留 ROW_FORMAT=DYNAMIC，不回退为 COMPACT（避免 MySQL 5.6 触发 767 字节索引超长报错）。
     *
     * @return void
     */
    public function down()
    {
        $this->assertMysqlAdapter();

        $preflightErrors = [];
        $alterStatements = [];
        $needDropPrimaryKey = false;

        // 1. 检查 admin_panel & cron_config 是否需要还原主键为 UNIQUE KEY
        foreach (self::PRIMARY_KEY_TARGETS as $logicalTable => $pkConfig) {
            if (!$this->hasTable($logicalTable)) {
                continue;
            }
            $physicalTable = $this->resolvePhysicalTableName($logicalTable);
            $indexes = $this->fetchTableIndexes($physicalTable);
            $pkCols = $indexes['PRIMARY']['columns'] ?? null;
            if ($pkCols === $pkConfig['columns']) {
                $needDropPrimaryKey = true;
                $uniqueName = $pkConfig['unique_name'];
                $clauses = ['DROP PRIMARY KEY'];
                $hasEquivalentUnique = false;
                foreach ($indexes as $keyName => $meta) {
                    if (strtoupper($keyName) === 'PRIMARY') {
                        continue;
                    }
                    if ($meta['unique'] && empty($meta['has_prefix']) && $meta['columns'] === $pkConfig['columns']) {
                        $hasEquivalentUnique = true;
                        break;
                    }
                }
                if (!$hasEquivalentUnique) {
                    $targetUniqueName = isset($indexes[$uniqueName]) ? ('uniq_' . $uniqueName) : $uniqueName;
                    $quotedCols = implode(', ', array_map([$this, 'quoteIdentifier'], $pkConfig['columns']));
                    $clauses[] = 'ADD UNIQUE KEY ' . $this->quoteIdentifier($targetUniqueName) . " ({$quotedCols})";
                }
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        if ($needDropPrimaryKey && $this->isSqlRequirePrimaryKeyEnabled()) {
            $preflightErrors[] = '当前数据库开启了 sql_require_primary_key=ON，拒绝移除 admin_panel / cron_config 主键';
        }

        // 2. user_operate_log: user_id -> smallint(6) NOT NULL, ip -> char(20) NOT NULL DEFAULT ''
        if ($this->hasTable('user_operate_log')) {
            $physicalTable = $this->resolvePhysicalTableName('user_operate_log');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['user_id']) && !$this->isExactSignedInt($columns['user_id'], 'smallint')) {
                $outOfRange = $this->countRowsWhere(
                    $physicalTable,
                    $this->quoteIdentifier('user_id') . ' > 32767 OR ' . $this->quoteIdentifier('user_id') . ' < -32768'
                );
                if ($outOfRange > 0) {
                    $preflightErrors[] = "表 {$physicalTable} 存在 {$outOfRange} 条 user_id 超出 smallint(6) 范围的记录，拒绝有损回滚";
                } else {
                    $clauses[] = "MODIFY COLUMN `user_id` smallint(6) NOT NULL COMMENT '操作帐号ID'";
                }
            }
            if (isset($columns['ip']) && !$this->isExactChar($columns['ip'], 20)) {
                $overLong = $this->countRowsWhere($physicalTable, 'CHAR_LENGTH(' . $this->quoteIdentifier('ip') . ') > 20');
                if ($overLong > 0) {
                    $preflightErrors[] = "表 {$physicalTable} 存在 {$overLong} 条长度超过 20 字符的 ip 记录，拒绝有损回滚";
                } else {
                    $clauses[] = "MODIFY COLUMN `ip` char(20) NOT NULL DEFAULT '' COMMENT 'IP'";
                }
            }

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 3. attachment: upload_ip -> varchar(16) NOT NULL DEFAULT ''（保留 ROW_FORMAT=DYNAMIC）
        if ($this->hasTable('attachment')) {
            $physicalTable = $this->resolvePhysicalTableName('attachment');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['upload_ip']) && !$this->isExactVarchar($columns['upload_ip'], 16)) {
                $overLong = $this->countRowsWhere($physicalTable, 'CHAR_LENGTH(' . $this->quoteIdentifier('upload_ip') . ') > 16');
                if ($overLong > 0) {
                    $preflightErrors[] = "表 {$physicalTable} 存在 {$overLong} 条长度超过 16 字符的 upload_ip 记录，拒绝有损回滚";
                } else {
                    $clauses[] = "MODIFY COLUMN `upload_ip` varchar(16) NOT NULL DEFAULT '' COMMENT '上传ip'";
                }
            }

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 4. user: role_id -> tinyint(4) unsigned NOT NULL DEFAULT '0', info -> text NOT NULL
        if ($this->hasTable('user')) {
            $physicalTable = $this->resolvePhysicalTableName('user');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['role_id']) && !$this->isExactUnsignedInt($columns['role_id'], 'tinyint')) {
                $outOfRange = $this->countRowsWhere(
                    $physicalTable,
                    $this->quoteIdentifier('role_id') . ' > 255 OR ' . $this->quoteIdentifier('role_id') . ' < 0'
                );
                if ($outOfRange > 0) {
                    $preflightErrors[] = "表 {$physicalTable} 存在 {$outOfRange} 条 role_id 超出 tinyint(4) unsigned 范围的记录，拒绝有损回滚";
                } else {
                    $clauses[] = "MODIFY COLUMN `role_id` tinyint(4) unsigned NOT NULL DEFAULT '0' COMMENT '对应角色ID'";
                }
            }
            $clauses = array_merge($clauses, $this->planNullableTextRollbacks($physicalTable, 'user', $columns, $preflightErrors));

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 5. operation_log: uid -> smallint(6) NOT NULL DEFAULT '0', params/response -> text NOT NULL
        if ($this->hasTable('operation_log')) {
            $physicalTable = $this->resolvePhysicalTableName('operation_log');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['uid']) && !$this->isExactSignedInt($columns['uid'], 'smallint')) {
                $outOfRange = $this->countRowsWhere(
                    $physicalTable,
                    $this->quoteIdentifier('uid') . ' > 32767 OR ' . $this->quoteIdentifier('uid') . ' < -32768'
                );
                if ($outOfRange > 0) {
                    $preflightErrors[] = "表 {$physicalTable} 存在 {$outOfRange} 条 uid 超出 smallint(6) 范围的记录，拒绝有损回滚";
                } else {
                    $clauses[] = "MODIFY COLUMN `uid` smallint(6) NOT NULL DEFAULT '0' COMMENT '操作帐号ID'";
                }
            }
            $clauses = array_merge($clauses, $this->planNullableTextRollbacks($physicalTable, 'operation_log', $columns, $preflightErrors));

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 6. module: module -> varchar(15) NOT NULL
        if ($this->hasTable('module')) {
            $physicalTable = $this->resolvePhysicalTableName('module');
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = [];

            if (isset($columns['module']) && !$this->isExactVarchar($columns['module'], 15)) {
                $overLong = $this->countRowsWhere($physicalTable, 'CHAR_LENGTH(' . $this->quoteIdentifier('module') . ') > 15');
                if ($overLong > 0) {
                    $preflightErrors[] = "表 {$physicalTable} 存在 {$overLong} 条长度超过 15 字符的 module 记录，拒绝有损回滚";
                } else {
                    $clauses[] = "MODIFY COLUMN `module` varchar(15) NOT NULL COMMENT '模块'";
                }
            }

            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        // 7. 其余 TEXT/LONGTEXT 恢复 NOT NULL
        foreach (['email_send_log', 'kv', 'queue_failed_jobs', 'downloader'] as $logicalTable) {
            if (!$this->hasTable($logicalTable)) {
                continue;
            }
            $physicalTable = $this->resolvePhysicalTableName($logicalTable);
            $columns = $this->fetchTableColumns($physicalTable);
            $clauses = $this->planNullableTextRollbacks($physicalTable, $logicalTable, $columns, $preflightErrors);
            if (!empty($clauses)) {
                $alterStatements[] = $this->buildAlterTableSql($physicalTable, $clauses);
            }
        }

        if (!empty($preflightErrors)) {
            throw new \RuntimeException(
                "回滚迁移前置校验未通过，拒绝有损回滚（未执行任何表结构变更）：\n- " . implode("\n- ", $preflightErrors)
            );
        }

        foreach ($alterStatements as $sql) {
            $this->execute($sql);
        }
    }

    /**
     * 规划无符号整数列升级子句（幂等且不缩窄更宽类型）
     *
     * @param string $physicalTable
     * @param string $columnName
     * @param array  $meta
     * @param string $minBaseType
     * @param string $comment
     * @param array  $preflightErrors
     * @return string|null
     */
    protected function planUnsignedIntUpgrade(
        string $physicalTable,
        string $columnName,
        array $meta,
        string $minBaseType,
        string $comment,
        array &$preflightErrors
    ): ?string {
        $baseType = $meta['base_type'];
        $targetRank = self::INT_TYPE_RANK[$minBaseType] ?? 4;
        $currentRank = self::INT_TYPE_RANK[$baseType] ?? 0;

        if ($currentRank >= $targetRank
            && $meta['unsigned'] === true
            && $meta['nullable'] === false
            && (string) ($meta['default'] ?? '') === '0'
        ) {
            return null;
        }

        if ($meta['nullable'] === true) {
            $nullCount = $this->countRowsWhere($physicalTable, $this->quoteIdentifier($columnName) . ' IS NULL');
            if ($nullCount > 0) {
                $preflightErrors[] = "表 {$physicalTable} 存在 {$nullCount} 条 {$columnName} 为 NULL 的记录，无法转为 NOT NULL";
            }
        }

        if (!$meta['unsigned']) {
            $negCount = $this->countRowsWhere($physicalTable, $this->quoteIdentifier($columnName) . ' < 0');
            if ($negCount > 0) {
                $preflightErrors[] = "表 {$physicalTable} 存在 {$negCount} 条 {$columnName} < 0 的历史记录，拒绝转为 UNSIGNED";
            }
        }

        $finalBaseType = ($currentRank > $targetRank && isset(self::INT_TYPE_DECL[$baseType]))
            ? $baseType
            : $minBaseType;
        $typeDecl = self::INT_TYPE_DECL[$finalBaseType] ?? 'int(10)';
        $finalComment = $meta['comment'] !== '' ? $meta['comment'] : $comment;

        return 'MODIFY COLUMN ' . $this->quoteIdentifier($columnName)
            . " {$typeDecl} unsigned NOT NULL DEFAULT '0'"
            . $this->formatCommentClause($finalComment);
    }

    /**
     * 规划 VARCHAR 列扩容子句（幂等且不缩窄更宽列）
     *
     * @param string $physicalTable
     * @param string $columnName
     * @param array  $meta
     * @param int    $minLength
     * @param bool   $withEmptyDefault
     * @param string $comment
     * @param array  $preflightErrors
     * @return string|null
     */
    protected function planVarcharUpgrade(
        string $physicalTable,
        string $columnName,
        array $meta,
        int $minLength,
        bool $withEmptyDefault,
        string $comment,
        array &$preflightErrors
    ): ?string {
        $baseType = $meta['base_type'];
        $length = (int) ($meta['length'] ?? 0);

        // 若已被人工升级为 TEXT 系列，不缩窄回 VARCHAR
        if (in_array($baseType, self::TEXT_TYPES, true)) {
            return null;
        }

        $defaultOk = !$withEmptyDefault || ($meta['default'] !== null && (string) $meta['default'] === '');
        if ($baseType === 'varchar' && $length >= $minLength && $meta['nullable'] === false && $defaultOk) {
            return null;
        }

        if ($meta['nullable'] === true) {
            $nullCount = $this->countRowsWhere($physicalTable, $this->quoteIdentifier($columnName) . ' IS NULL');
            if ($nullCount > 0) {
                $preflightErrors[] = "表 {$physicalTable} 存在 {$nullCount} 条 {$columnName} 为 NULL 的记录，无法转为 NOT NULL";
            }
        }

        $targetLength = ($baseType === 'varchar' && $length > $minLength) ? $length : $minLength;
        $defaultClause = $withEmptyDefault ? " DEFAULT ''" : '';
        $finalComment = $meta['comment'] !== '' ? $meta['comment'] : $comment;

        return 'MODIFY COLUMN ' . $this->quoteIdentifier($columnName)
            . " varchar({$targetLength}) NOT NULL{$defaultClause}"
            . $this->formatCommentClause($finalComment);
    }

    /**
     * 规划无主键表增设主键的子句（幂等；若存在等价冗余 UNIQUE KEY 则单条 ALTER 原子替换）
     *
     * @param string $physicalTable
     * @param array  $columns
     * @param array  $indexes
     * @param array  $pkColumns
     * @param array  $columnDefs
     * @param array  $preflightErrors
     * @return array
     */
    protected function planAddPrimaryKey(
        string $physicalTable,
        array $columns,
        array $indexes,
        array $pkColumns,
        array $columnDefs,
        array &$preflightErrors
    ): array {
        if (isset($indexes['PRIMARY'])) {
            return [];
        }

        $clauses = [];
        foreach ($pkColumns as $pkCol) {
            if (!isset($columns[$pkCol])) {
                $preflightErrors[] = "表 {$physicalTable} 缺少目标主键列 {$pkCol}";
                return [];
            }
            if ($columns[$pkCol]['nullable'] === true) {
                $nullCount = $this->countRowsWhere($physicalTable, $this->quoteIdentifier($pkCol) . ' IS NULL');
                if ($nullCount > 0) {
                    $preflightErrors[] = "表 {$physicalTable} 存在 {$nullCount} 条 {$pkCol} 为 NULL 的记录，无法设为主键";
                } elseif (isset($columnDefs[$pkCol])) {
                    $clauses[] = 'MODIFY COLUMN ' . $this->quoteIdentifier($pkCol) . ' ' . $columnDefs[$pkCol];
                }
            }
        }

        $quotedCols = array_map([$this, 'quoteIdentifier'], $pkColumns);
        $groupBySql = implode(', ', $quotedCols);
        $dupRow = $this->fetchRow(
            'SELECT COUNT(*) AS cnt FROM (SELECT 1 FROM '
            . $this->quoteIdentifier($physicalTable)
            . " GROUP BY {$groupBySql} HAVING COUNT(*) > 1) AS dup_pk_check"
        );
        $dupGroups = (int) ($dupRow['cnt'] ?? 0);
        if ($dupGroups > 0) {
            $preflightErrors[] = "表 {$physicalTable} 存在 {$dupGroups} 组重复主键记录（" . implode(',', $pkColumns) . '），无法增设 PRIMARY KEY';
        }

        foreach ($indexes as $keyName => $meta) {
            if (strtoupper($keyName) === 'PRIMARY') {
                continue;
            }
            if ($meta['unique'] && empty($meta['has_prefix']) && $meta['columns'] === $pkColumns) {
                $clauses[] = 'DROP INDEX ' . $this->quoteIdentifier($keyName);
            }
        }

        $clauses[] = 'ADD PRIMARY KEY (' . $groupBySql . ')';
        return $clauses;
    }

    /**
     * 规划将 TEXT/LONGTEXT NOT NULL 调整为可空（保留现有更大文本类型，绝不缩窄）
     *
     * @param string $logicalTable
     * @param array  $columns
     * @return array
     */
    protected function planNullableTextUpgrades(string $logicalTable, array $columns): array
    {
        $targets = self::NULLABLE_TEXT_COLUMNS[$logicalTable] ?? [];
        $clauses = [];
        foreach ($targets as $columnName => $spec) {
            if (!isset($columns[$columnName])) {
                continue;
            }
            $meta = $columns[$columnName];
            if (!in_array($meta['base_type'], self::TEXT_TYPES, true)) {
                continue;
            }
            if ($meta['nullable'] === true) {
                continue;
            }
            $finalComment = $meta['comment'] !== '' ? $meta['comment'] : $spec['comment'];
            $clauses[] = 'MODIFY COLUMN ' . $this->quoteIdentifier($columnName)
                . ' ' . $meta['base_type'] . ' NULL'
                . $this->formatCommentClause($finalComment);
        }
        return $clauses;
    }

    /**
     * 规划将可空 TEXT/LONGTEXT 回滚为 NOT NULL（存在 NULL 数据时写入预检错误拒绝有损回滚）
     *
     * @param string $physicalTable
     * @param string $logicalTable
     * @param array  $columns
     * @param array  $preflightErrors
     * @return array
     */
    protected function planNullableTextRollbacks(
        string $physicalTable,
        string $logicalTable,
        array $columns,
        array &$preflightErrors
    ): array {
        $targets = self::NULLABLE_TEXT_COLUMNS[$logicalTable] ?? [];
        $clauses = [];
        foreach ($targets as $columnName => $spec) {
            if (!isset($columns[$columnName])) {
                continue;
            }
            $meta = $columns[$columnName];
            if (!in_array($meta['base_type'], self::TEXT_TYPES, true)) {
                continue;
            }
            if ($meta['nullable'] === false) {
                continue;
            }
            $nullCount = $this->countRowsWhere($physicalTable, $this->quoteIdentifier($columnName) . ' IS NULL');
            if ($nullCount > 0) {
                $preflightErrors[] = "表 {$physicalTable} 存在 {$nullCount} 条 {$columnName} 为 NULL 的记录，拒绝有损回滚为 NOT NULL";
                continue;
            }
            $finalComment = $meta['comment'] !== '' ? $meta['comment'] : $spec['comment'];
            $clauses[] = 'MODIFY COLUMN ' . $this->quoteIdentifier($columnName)
                . ' ' . $meta['base_type'] . ' NOT NULL'
                . $this->formatCommentClause($finalComment);
        }
        return $clauses;
    }

    /**
     * 校验当前迁移适配器为 MySQL / MariaDB
     *
     * @return void
     */
    protected function assertMysqlAdapter(): void
    {
        $inner = $this->unwrapAdapter($this->requireAdapter());
        $adapterType = strtolower((string) $inner->getAdapterType());
        if ($adapterType !== '' && strpos($adapterType, 'mysql') === false && strpos($adapterType, 'mariadb') === false) {
            throw new \RuntimeException(
                "迁移 FixSchemaCompatibilityAndColumnWidths 仅支持 MySQL/MariaDB，当前驱动为: {$adapterType}"
            );
        }
    }

    /**
     * 获取当前适配器（未初始化时抛异常）
     *
     * @return AdapterInterface
     */
    protected function requireAdapter(): AdapterInterface
    {
        $adapter = $this->getAdapter();
        if ($adapter === null) {
            throw new \RuntimeException('未初始化数据库迁移适配器');
        }
        return $adapter;
    }

    /**
     * 解包 AdapterWrapper 获取最内层物理适配器
     *
     * @param AdapterInterface $adapter
     * @return AdapterInterface
     */
    protected function unwrapAdapter(AdapterInterface $adapter): AdapterInterface
    {
        $inner = $adapter;
        while ($inner instanceof AdapterWrapper) {
            $inner = $inner->getAdapter();
        }
        return $inner;
    }

    /**
     * 解析逻辑表名对应的带前缀物理表名
     *
     * @param string $logicalTable 不含前缀的逻辑表名
     * @return string
     */
    protected function resolvePhysicalTableName(string $logicalTable): string
    {
        $adapter = $this->requireAdapter();
        $physicalTable = $logicalTable;
        $inner = $adapter;
        $resolvedByPrefixAdapter = false;
        while ($inner instanceof AdapterWrapper) {
            if ($inner instanceof TablePrefixAdapter) {
                $physicalTable = $inner->getAdapterTableName($logicalTable);
                $resolvedByPrefixAdapter = true;
            }
            $inner = $inner->getAdapter();
        }
        if (!$resolvedByPrefixAdapter) {
            $options = $inner->getOptions();
            $prefix = (string) ($options['table_prefix'] ?? '');
            $suffix = (string) ($options['table_suffix'] ?? '');
            $physicalTable = $prefix . $logicalTable . $suffix;
        }
        return $physicalTable;
    }

    /**
     * 读取表的所有列元数据（键为小写列名）
     *
     * @param string $physicalTable
     * @return array<string, array>
     */
    protected function fetchTableColumns(string $physicalTable): array
    {
        $rows = $this->fetchAll('SHOW FULL COLUMNS FROM ' . $this->quoteIdentifier($physicalTable));
        $columns = [];
        foreach ($rows as $row) {
            $field = strtolower((string) ($row['Field'] ?? $row['field'] ?? ''));
            if ($field === '') {
                continue;
            }
            $rawType = (string) ($row['Type'] ?? $row['type'] ?? '');
            $parsed = $this->parseColumnType($rawType);
            $nullFlag = strtoupper((string) ($row['Null'] ?? $row['null'] ?? 'NO'));
            $columns[$field] = [
                'name'      => $field,
                'raw_type'  => $rawType,
                'base_type' => $parsed['base_type'],
                'length'    => $parsed['length'],
                'unsigned'  => $parsed['unsigned'],
                'nullable'  => $nullFlag === 'YES',
                'default'   => array_key_exists('Default', $row) ? $row['Default'] : ($row['default'] ?? null),
                'comment'   => (string) ($row['Comment'] ?? $row['comment'] ?? ''),
            ];
        }
        return $columns;
    }

    /**
     * 读取表的所有索引元数据（按 Key_name 分组并按 Seq_in_index 排序）
     *
     * @param string $physicalTable
     * @return array<string, array{unique: bool, columns: string[]}>
     */
    protected function fetchTableIndexes(string $physicalTable): array
    {
        $rows = $this->fetchAll('SHOW INDEX FROM ' . $this->quoteIdentifier($physicalTable));
        $grouped = [];
        foreach ($rows as $row) {
            $keyName = (string) ($row['Key_name'] ?? $row['key_name'] ?? '');
            if ($keyName === '') {
                continue;
            }
            $normalizedKey = strtoupper($keyName) === 'PRIMARY' ? 'PRIMARY' : $keyName;
            $seq = (int) ($row['Seq_in_index'] ?? $row['seq_in_index'] ?? 1);
            $colName = strtolower((string) ($row['Column_name'] ?? $row['column_name'] ?? ''));
            $nonUnique = (int) ($row['Non_unique'] ?? $row['non_unique'] ?? 1);
            $subPart = $row['Sub_part'] ?? $row['sub_part'] ?? null;
            if (!isset($grouped[$normalizedKey])) {
                $grouped[$normalizedKey] = [
                    'unique'     => $nonUnique === 0,
                    'has_prefix' => false,
                    'entries'    => [],
                ];
            }
            if ($subPart !== null && $subPart !== '') {
                $grouped[$normalizedKey]['has_prefix'] = true;
            }
            $grouped[$normalizedKey]['entries'][$seq] = $colName;
        }

        $indexes = [];
        foreach ($grouped as $keyName => $meta) {
            ksort($meta['entries'], SORT_NUMERIC);
            $indexes[$keyName] = [
                'unique'     => $meta['unique'],
                'has_prefix' => $meta['has_prefix'],
                'columns'    => array_values($meta['entries']),
            ];
        }
        return $indexes;
    }

    /**
     * 读取表当前的 InnoDB Row_format
     *
     * @param string $physicalTable
     * @return string|null
     */
    protected function fetchTableRowFormat(string $physicalTable): ?string
    {
        $escapedName = $this->escapeSqlString($physicalTable);
        $row = $this->fetchRow("SHOW TABLE STATUS WHERE Name = '{$escapedName}'");
        if (!is_array($row) || empty($row)) {
            return null;
        }
        $format = $row['Row_format'] ?? $row['row_format'] ?? $row['ROW_FORMAT'] ?? null;
        return $format !== null ? (string) $format : null;
    }

    /**
     * 检测当前数据库会话/实例是否开启了 sql_require_primary_key
     *
     * @return bool
     */
    protected function isSqlRequirePrimaryKeyEnabled(): bool
    {
        try {
            $row = $this->fetchRow('SELECT @@sql_require_primary_key AS val');
            if (!is_array($row)) {
                return false;
            }
            $val = $row['val'] ?? $row['VAL'] ?? null;
            if (is_string($val)) {
                $lower = strtolower(trim($val));
                return $lower === '1' || $lower === 'on' || $lower === 'true';
            }
            return (int) $val === 1;
        } catch (\Throwable $e) {
            // MySQL 5.6/5.7 不存在 sql_require_primary_key 系统变量，按关闭处理
            return false;
        }
    }

    /**
     * 统计满足条件的行数
     *
     * @param string $physicalTable
     * @param string $whereSql
     * @return int
     */
    protected function countRowsWhere(string $physicalTable, string $whereSql): int
    {
        $row = $this->fetchRow(
            'SELECT COUNT(*) AS cnt FROM ' . $this->quoteIdentifier($physicalTable) . ' WHERE ' . $whereSql
        );
        return (int) ($row['cnt'] ?? $row['CNT'] ?? 0);
    }

    /**
     * 解析 MySQL 列类型字符串（兼容 MySQL 5.6/5.7 与 MySQL 8.0 无显示宽度格式）
     *
     * @param string $rawType
     * @return array{base_type: string, length: int|null, unsigned: bool}
     */
    protected function parseColumnType(string $rawType): array
    {
        $trimmed = trim($rawType);
        if (preg_match('/^([a-z]+)(?:\((\d+)\))?/i', $trimmed, $matches) === 1) {
            $baseType = strtolower($matches[1]);
            $length = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : null;
            $unsigned = preg_match('/\bunsigned\b/i', $trimmed) === 1;
            return [
                'base_type' => $baseType,
                'length'    => $length,
                'unsigned'  => $unsigned,
            ];
        }
        return [
            'base_type' => strtolower($trimmed),
            'length'    => null,
            'unsigned'  => false,
        ];
    }

    /**
     * 判断列是否精确为有符号指定整型
     *
     * @param array  $meta
     * @param string $baseType
     * @return bool
     */
    protected function isExactSignedInt(array $meta, string $baseType): bool
    {
        return $meta['base_type'] === $baseType && $meta['unsigned'] === false && $meta['nullable'] === false;
    }

    /**
     * 判断列是否精确为无符号指定整型
     *
     * @param array  $meta
     * @param string $baseType
     * @return bool
     */
    protected function isExactUnsignedInt(array $meta, string $baseType): bool
    {
        return $meta['base_type'] === $baseType && $meta['unsigned'] === true && $meta['nullable'] === false;
    }

    /**
     * 判断列是否精确为指定长度 CHAR NOT NULL
     *
     * @param array $meta
     * @param int   $length
     * @return bool
     */
    protected function isExactChar(array $meta, int $length): bool
    {
        return $meta['base_type'] === 'char' && (int) ($meta['length'] ?? 0) === $length && $meta['nullable'] === false;
    }

    /**
     * 判断列是否精确为指定长度 VARCHAR NOT NULL
     *
     * @param array $meta
     * @param int   $length
     * @return bool
     */
    protected function isExactVarchar(array $meta, int $length): bool
    {
        return $meta['base_type'] === 'varchar' && (int) ($meta['length'] ?? 0) === $length && $meta['nullable'] === false;
    }

    /**
     * 拼装单表合并 ALTER TABLE 语句
     *
     * @param string   $physicalTable
     * @param string[] $clauses
     * @return string
     */
    protected function buildAlterTableSql(string $physicalTable, array $clauses): string
    {
        return 'ALTER TABLE ' . $this->quoteIdentifier($physicalTable) . ' ' . implode(', ', $clauses);
    }

    /**
     * 格式化列 COMMENT 子句
     *
     * @param string $comment
     * @return string
     */
    protected function formatCommentClause(string $comment): string
    {
        if ($comment === '') {
            return '';
        }
        return " COMMENT '" . $this->escapeSqlString($comment) . "'";
    }

    /**
     * 反引号转义标识符
     *
     * @param string $identifier
     * @return string
     */
    protected function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * 单引号字面量安全转义
     *
     * @param string $value
     * @return string
     */
    protected function escapeSqlString(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "''"], $value);
    }
}
