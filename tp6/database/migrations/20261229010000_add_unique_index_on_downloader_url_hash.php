<?php

use think\facade\Db;
use think\migration\Migrator;

use app\downloader\model\DownloaderModel;

/**
 * 为下载中心表 cms_downloader 的 downloader_url_hash 增加 UNIQUE 唯一约束
 *
 * 仅当表已存在（站点已安装 downloader 模块）时执行：
 * 1. 先对历史重复 downloader_url_hash 按状态优先级（成功 > 下载中 > 待下载 > 失败，同状态保留最新 ID）安全去重；
 * 2. 将普通索引替换为唯一索引，防范并发建单重复入库与同路径写冲突。
 * down() 还原为普通索引，不丢数据。
 */
class AddUniqueIndexOnDownloaderUrlHash extends Migrator
{
    /**
     * 索引名称（与 Downloader.sql 保持一致）
     */
    private const INDEX_NAME = 'downloader_url_hash';

    /**
     * 状态保留优先级（值越小优先级越高）
     */
    private const STATE_PRIORITY = [
        DownloaderModel::STATE_SUCCESS    => 1,
        DownloaderModel::STATE_PROCESSING => 2,
        DownloaderModel::STATE_WAIT       => 3,
        DownloaderModel::STATE_FAIL       => 4,
    ];

    /**
     * 升级：去重并将 downloader_url_hash 升级为唯一索引
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasTable('downloader')) {
            return;
        }

        if ($this->hasUniqueHashIndex()) {
            return;
        }

        $this->deduplicateUrlHashes();

        $table = $this->table('downloader');
        if ($table->hasIndex(['downloader_url_hash'])) {
            $table->removeIndex(['downloader_url_hash'])->update();
        }
        $table->addIndex(['downloader_url_hash'], [
            'unique' => true,
            'name'   => self::INDEX_NAME,
        ])->update();
    }

    /**
     * 回滚：将 downloader_url_hash 还原为普通索引
     *
     * @return void
     */
    public function down()
    {
        if (!$this->hasTable('downloader')) {
            return;
        }

        if (!$this->hasUniqueHashIndex()) {
            return;
        }

        $table = $this->table('downloader');
        $table->removeIndex(['downloader_url_hash'])->update();
        $table->addIndex(['downloader_url_hash'], [
            'unique' => false,
            'name'   => self::INDEX_NAME,
        ])->update();
    }

    /**
     * 安全清理历史重复的 downloader_url_hash 记录（保留优先级最高、ID 最新的一条）
     *
     * @return int 被清理的重复记录数
     */
    public function deduplicateUrlHashes(): int
    {
        $duplicates = Db::name('downloader')
            ->field('downloader_url_hash')
            ->whereNotNull('downloader_url_hash')
            ->group('downloader_url_hash')
            ->having('COUNT(*) > 1')
            ->select()
            ->toArray();

        $deletedCount = 0;
        foreach ($duplicates as $dup) {
            $hash = $dup['downloader_url_hash'];
            $rows = Db::name('downloader')
                ->field('downloader_id, downloader_state')
                ->where('downloader_url_hash', '=', $hash)
                ->select()
                ->toArray();
            if (count($rows) <= 1) {
                continue;
            }

            usort($rows, function (array $a, array $b): int {
                $prioA = self::STATE_PRIORITY[(int) ($a['downloader_state'] ?? 0)] ?? 99;
                $prioB = self::STATE_PRIORITY[(int) ($b['downloader_state'] ?? 0)] ?? 99;
                if ($prioA !== $prioB) {
                    return $prioA <=> $prioB;
                }
                return ((int) ($b['downloader_id'] ?? 0)) <=> ((int) ($a['downloader_id'] ?? 0));
            });

            // 保留排序首位，删除其余重复记录
            array_shift($rows);
            $deleteIds = array_map(static function (array $row): int {
                return (int) $row['downloader_id'];
            }, $rows);
            if (!empty($deleteIds)) {
                $deletedCount += (int) Db::name('downloader')
                    ->whereIn('downloader_id', $deleteIds)
                    ->delete();
            }
        }

        return $deletedCount;
    }

    /**
     * 检查 downloader 表是否已存在 downloader_url_hash 唯一索引
     *
     * @return bool
     */
    protected function hasUniqueHashIndex(): bool
    {
        $table = $this->table('downloader');
        $indexes = $table->getIndexes();
        foreach ($indexes as $index) {
            $columns = $index->getColumns();
            if ($columns === ['downloader_url_hash'] && $index->getType() === \Phinx\Db\Table\Index::UNIQUE) {
                return true;
            }
        }
        return false;
    }
}
