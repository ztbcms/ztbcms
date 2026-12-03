<?php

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
        if ($table->hasColumn('connection')) {
            $table->changeColumn('connection', 'string', [
                'limit' => 64,
                'default' => '',
                'null' => false,
                'comment' => '队列连接名',
            ]);
            $table->update();
        }
    }
}
