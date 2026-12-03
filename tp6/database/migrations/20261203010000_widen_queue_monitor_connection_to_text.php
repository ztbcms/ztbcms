<?php

use Phinx\Db\Adapter\AdapterWrapper;
use Phinx\Db\Adapter\TablePrefixAdapter;
use app\common\service\queue\QueueMonitorService;
use think\migration\Migrator;

/**
 * 将队列执行监控表 connection 字段由 varchar(64) 扩展为 text 以保存完整连接名
 */
class WidenQueueMonitorConnectionToText extends Migrator
{
    /**
     * 将 queue_monitor.connection 升级为 TEXT NOT NULL（与 queue_failed_jobs 保持一致）
     *
     * @return void
     */
    public function up()
    {
        $tableName = QueueMonitorService::table() ?: 'queue_monitor';
        if (!$this->hasTable($tableName)) {
            return;
        }
        $table = $this->table($tableName);
        if ($table->hasColumn('connection')) {
            $table->changeColumn('connection', 'text', [
                'null' => false,
                'comment' => '队列连接名',
            ]);
            $table->update();
        }
    }

    /**
     * 回滚 queue_monitor.connection 为 VARCHAR(64) NOT NULL DEFAULT ''
     *
     * @return void
     */
    public function down()
    {
        $tableName = QueueMonitorService::table() ?: 'queue_monitor';
        if (!$this->hasTable($tableName)) {
            return;
        }
        $table = $this->table($tableName);
        if (!$table->hasColumn('connection')) {
            return;
        }

        $adapter = $this->getAdapter();
        if ($adapter === null) {
            throw new \RuntimeException('未初始化数据库迁移适配器，无法回滚 queue_monitor.connection');
        }
        $physicalTableName = $tableName;
        $innerAdapter = $adapter;
        while ($innerAdapter instanceof AdapterWrapper) {
            if ($innerAdapter instanceof TablePrefixAdapter) {
                $physicalTableName = $innerAdapter->getAdapterTableName($tableName);
            }
            $innerAdapter = $innerAdapter->getAdapter();
        }
        $quotedTable = $adapter->quoteTableName($physicalTableName);
        $quotedColumn = $adapter->quoteColumnName('connection');
        $adapterType = strtolower((string)$innerAdapter->getAdapterType());
        $lengthExpr = $adapterType === 'sqlite'
            ? "LENGTH({$quotedColumn})"
            : "CHAR_LENGTH({$quotedColumn})";
        $row = $this->fetchRow("SELECT COUNT(*) AS cnt FROM {$quotedTable} WHERE {$lengthExpr} > 64");
        if (intval($row['cnt'] ?? 0) > 0) {
            throw new \RuntimeException(
                "表 {$physicalTableName} 中存在长度超过 64 字符的 connection 记录，拒绝有损回滚为 VARCHAR(64)；如需回退应用代码请保留 TEXT 列或先清理超长记录"
            );
        }

        $table->changeColumn('connection', 'string', [
            'limit' => 64,
            'default' => '',
            'null' => false,
            'comment' => '队列连接名',
        ]);
        $table->update();
    }
}
