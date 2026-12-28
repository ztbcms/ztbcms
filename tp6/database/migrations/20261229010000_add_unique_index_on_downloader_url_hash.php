<?php

use think\facade\Db;
use think\migration\Migrator;

use app\downloader\model\DownloaderModel;

/**
 * 为下载中心表 cms_downloader 的 downloader_url_hash 增加 UNIQUE 唯一约束
 *
 * 仅当表已存在（站点已安装 downloader 模块）时执行：
 * 1. 对历史重复 downloader_url_hash 按状态优先级（成功 > 下载中 > 待下载 > 失败，同状态保留最新 ID）保留一条原始 Hash；
 * 2. 其余历史重复行不物理删除，而是改写为可逆占位值 `dup:<downloader_id>:<original_hash>`，保留全部历史记录与字段；
 * 3. 将普通索引替换为唯一索引，防范并发建单重复入库与同路径写冲突。
 * down() 将唯一索引还原为普通索引，并将 `dup:<downloader_id>:<original_hash>` 逐条无损还原为原始 Hash。
 */
class AddUniqueIndexOnDownloaderUrlHash extends Migrator
{
    /**
     * 索引名称（与 Downloader.sql 保持一致）
     */
    public const INDEX_NAME = 'downloader_url_hash';

    /**
     * 可逆去重占位前缀（格式：dup:<downloader_id>:<original_hash>）
     */
    public const DUP_HASH_PREFIX = 'dup:';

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
     * 升级：无损标记重复记录并将 downloader_url_hash 升级为唯一索引
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasDownloaderTable()) {
            return;
        }

        $indexInfo = $this->inspectUrlHashIndex();
        if ($indexInfo['exists'] && $indexInfo['unique']) {
            return;
        }

        $this->markDuplicateUrlHashes();

        $fullTable = $this->resolveFullTableName();
        if ($indexInfo['exists'] && $indexInfo['name'] !== '') {
            $this->dropIndexByDriver($fullTable, $indexInfo['name']);
        }
        $this->createIndexByDriver($fullTable, self::INDEX_NAME, true);
    }

    /**
     * 回滚：将 downloader_url_hash 还原为普通索引并无损恢复历史重复 Hash
     *
     * @return void
     */
    public function down()
    {
        if (!$this->hasDownloaderTable()) {
            return;
        }

        $indexInfo = $this->inspectUrlHashIndex();
        if ($indexInfo['exists'] && $indexInfo['unique']) {
            $fullTable = $this->resolveFullTableName();
            $this->dropIndexByDriver($fullTable, $indexInfo['name']);
            $this->createIndexByDriver($fullTable, self::INDEX_NAME, false);
        }

        $this->restoreDuplicateUrlHashes();
    }

    /**
     * 无损处理历史重复的 downloader_url_hash（保留优先级最高、ID 最新的一条，其余改写为可逆占位值）
     *
     * @return int 被改写的历史重复记录数
     */
    public function markDuplicateUrlHashes(): int
    {
        $duplicates = Db::name('downloader')
            ->field('downloader_url_hash')
            ->whereNotNull('downloader_url_hash')
            ->group('downloader_url_hash')
            ->having('COUNT(*) > 1')
            ->select()
            ->toArray();

        $markedCount = 0;
        foreach ($duplicates as $dup) {
            $hash = (string) $dup['downloader_url_hash'];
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

            // 保留排序首位原 Hash，其余行改写为可逆占位值（不物理删除任何历史记录）
            array_shift($rows);
            foreach ($rows as $row) {
                $id = (int) $row['downloader_id'];
                $markedHash = self::DUP_HASH_PREFIX . $id . ':' . $hash;
                $markedCount += (int) Db::name('downloader')
                    ->where('downloader_id', '=', $id)
                    ->where('downloader_url_hash', '=', $hash)
                    ->update(['downloader_url_hash' => $markedHash]);
            }
        }

        return $markedCount;
    }

    /**
     * 无损还原由 markDuplicateUrlHashes() 改写的历史重复 Hash
     *
     * @return int 被还原的记录数
     */
    public function restoreDuplicateUrlHashes(): int
    {
        $rows = Db::name('downloader')
            ->field('downloader_id, downloader_url_hash')
            ->whereLike('downloader_url_hash', self::DUP_HASH_PREFIX . '%')
            ->select()
            ->toArray();

        $restoredCount = 0;
        foreach ($rows as $row) {
            $id = (int) $row['downloader_id'];
            $markedHash = (string) $row['downloader_url_hash'];
            $expectedPrefix = self::DUP_HASH_PREFIX . $id . ':';
            if (strpos($markedHash, $expectedPrefix) !== 0) {
                continue;
            }
            $originalHash = substr($markedHash, strlen($expectedPrefix));
            $restoredCount += (int) Db::name('downloader')
                ->where('downloader_id', '=', $id)
                ->where('downloader_url_hash', '=', $markedHash)
                ->update(['downloader_url_hash' => $originalHash]);
        }

        return $restoredCount;
    }

    /**
     * 检查 downloader 表是否存在（兼容 Phinx 与 SQLite 单元测试环境）
     *
     * @return bool
     */
    protected function hasDownloaderTable(): bool
    {
        if ($this->isSqliteDriver()) {
            $fullTable = $this->resolveFullTableName();
            $rows = Db::query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$fullTable]);
            return !empty($rows);
        }

        return $this->hasTable('downloader');
    }

    /**
     * 获取带表前缀的完整表名
     *
     * @return string
     */
    protected function resolveFullTableName(): string
    {
        $prefix = (string) (Db::connect()->getConfig('prefix') ?? '');
        return $prefix . 'downloader';
    }

    /**
     * 判断当前数据库连接是否为 SQLite
     *
     * @return bool
     */
    protected function isSqliteDriver(): bool
    {
        $type = strtolower((string) (Db::connect()->getConfig('type') ?? ''));
        return strpos($type, 'sqlite') !== false;
    }

    /**
     * 通过数据库原生元数据查询 downloader_url_hash 单列索引状态
     *
     * @return array{exists: bool, unique: bool, name: string}
     */
    public function inspectUrlHashIndex(): array
    {
        $fullTable = $this->resolveFullTableName();

        if ($this->isSqliteDriver()) {
            $quotedTable = str_replace('"', '""', $fullTable);
            $indexList = Db::query('PRAGMA index_list("' . $quotedTable . '")');
            foreach ($indexList as $idx) {
                $idxName = (string) ($idx['name'] ?? '');
                if ($idxName === '') {
                    continue;
                }
                $quotedIdx = str_replace('"', '""', $idxName);
                $cols = Db::query('PRAGMA index_info("' . $quotedIdx . '")');
                if (count($cols) === 1 && strtolower((string) ($cols[0]['name'] ?? '')) === 'downloader_url_hash') {
                    return [
                        'exists' => true,
                        'unique' => ((int) ($idx['unique'] ?? 0)) === 1,
                        'name'   => $idxName,
                    ];
                }
            }
            return ['exists' => false, 'unique' => false, 'name' => ''];
        }

        $quotedTable = str_replace('`', '``', $fullTable);
        $rows = Db::query("SHOW INDEX FROM `{$quotedTable}`");
        $byKey = [];
        foreach ($rows as $row) {
            $keyName = (string) ($row['Key_name'] ?? $row['key_name'] ?? '');
            if ($keyName === '' || strtoupper($keyName) === 'PRIMARY') {
                continue;
            }
            $colName = strtolower((string) ($row['Column_name'] ?? $row['column_name'] ?? ''));
            $nonUnique = (int) ($row['Non_unique'] ?? $row['non_unique'] ?? 1);
            if (!isset($byKey[$keyName])) {
                $byKey[$keyName] = ['cols' => [], 'unique' => ($nonUnique === 0)];
            }
            $byKey[$keyName]['cols'][] = $colName;
        }

        foreach ($byKey as $keyName => $meta) {
            if ($meta['cols'] === ['downloader_url_hash']) {
                return [
                    'exists' => true,
                    'unique' => $meta['unique'],
                    'name'   => $keyName,
                ];
            }
        }

        return ['exists' => false, 'unique' => false, 'name' => ''];
    }

    /**
     * 按当前驱动删除指定索引
     *
     * @param string $fullTable 完整表名（含前缀）
     * @param string $indexName 索引名
     * @return void
     */
    protected function dropIndexByDriver(string $fullTable, string $indexName): void
    {
        if ($this->isSqliteDriver()) {
            $quotedIdx = str_replace('"', '""', $indexName);
            Db::execute('DROP INDEX IF EXISTS "' . $quotedIdx . '"');
            return;
        }

        $quotedTable = str_replace('`', '``', $fullTable);
        $quotedIdx = str_replace('`', '``', $indexName);
        Db::execute("ALTER TABLE `{$quotedTable}` DROP INDEX `{$quotedIdx}`");
    }

    /**
     * 按当前驱动创建 downloader_url_hash 普通或唯一索引
     *
     * @param string $fullTable 完整表名（含前缀）
     * @param string $indexName 索引名
     * @param bool   $unique    是否为唯一索引
     * @return void
     */
    protected function createIndexByDriver(string $fullTable, string $indexName, bool $unique): void
    {
        if ($this->isSqliteDriver()) {
            $quotedTable = str_replace('"', '""', $fullTable);
            $quotedIdx = str_replace('"', '""', $indexName);
            $uniqueSql = $unique ? 'UNIQUE ' : '';
            Db::execute('CREATE ' . $uniqueSql . 'INDEX "' . $quotedIdx . '" ON "' . $quotedTable . '" ("downloader_url_hash")');
            return;
        }

        $quotedTable = str_replace('`', '``', $fullTable);
        $quotedIdx = str_replace('`', '``', $indexName);
        $uniqueSql = $unique ? 'UNIQUE ' : '';
        Db::execute("ALTER TABLE `{$quotedTable}` ADD {$uniqueSql}INDEX `{$quotedIdx}` (`downloader_url_hash`)");
    }
}
