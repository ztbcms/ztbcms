<?php
/**
 * Author: jayinton
 */

namespace app\common\service\queue;

use app\common\libs\queue\connector\MonitorDatabase;
use app\common\service\BaseService;
use RuntimeException;
use Throwable;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;
use think\queue\connector\Database as DatabaseConnector;
use think\queue\connector\Redis as RedisConnector;
use think\queue\connector\Sync as SyncConnector;

/**
 * 队列监控-失败任务管理
 */
class QueueFailedJobService extends BaseService
{
    /**
     * 批量操作单次最大数量
     */
    const BATCH_LIMIT = 100;

    /**
     * 人工重试时写入 payload 的来源字段
     */
    const PAYLOAD_RETRIED_FROM = 'retried_from_failed_id';

    /**
     * 当前进程内正在执行外部/跨库重试的失败记录 ID 集合（防止同进程回调/重入并发）
     *
     * @var array<int, bool>
     */
    private static array $inFlightRetryIds = [];

    /**
     * 失败任务列表
     *
     * @param array $filters 筛选条件（queue、keyword、start_date、end_date）
     * @param int $page 页码
     * @param int $limit 每页数量
     * @return array
     */
    public function getList(array $filters, int $page, int $limit): array
    {
        $query = Db::name(QueueMonitorStatService::failedTable());
        if (!empty($filters['queue'])) {
            $query->where('queue', (string)$filters['queue']);
        }
        $keyword = trim((string)($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->whereLike('payload', '%' . addcslashes($keyword, '%_\\') . '%');
        }
        if (!empty($filters['start_date'])) {
            $start = strtotime((string)$filters['start_date'] . ' 00:00:00');
            if ($start) {
                $query->where('fail_time', '>=', date('Y-m-d H:i:s', $start));
            }
        }
        if (!empty($filters['end_date'])) {
            $end = strtotime((string)$filters['end_date'] . ' 23:59:59');
            if ($end) {
                $query->where('fail_time', '<=', date('Y-m-d H:i:s', $end));
            }
        }

        $total = (clone $query)->count();
        $rows = $query
            ->fieldRaw('id, connection, queue, fail_time, SUBSTR(payload, 1, 2000) AS payload_head, SUBSTR(exception, 1, 500) AS exception_head')
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'                => intval($row['id']),
                'connection'        => (string)$row['connection'],
                'queue'             => (string)$row['queue'],
                'fail_time'         => (string)$row['fail_time'],
                'job_name'          => self::parseJobName((string)$row['payload_head']),
                'exception_summary' => self::summarizeException((string)$row['exception_head']),
            ];
        }
        $queues = Db::name(QueueMonitorStatService::failedTable())->group('queue')->column('queue');
        sort($queues);

        return self::createReturn(true, [
            'items'       => $items,
            'page'        => $page,
            'limit'       => $limit,
            'total_items' => intval($total),
            'total_pages' => intval(ceil($total / max(1, $limit))),
            'queues'      => array_values($queues),
        ]);
    }

    /**
     * 失败任务详情
     *
     * @param int $id 失败任务ID
     * @return array
     */
    public function getDetail(int $id): array
    {
        $row = Db::name(QueueMonitorStatService::failedTable())->where('id', $id)->find();
        if (!$row) {
            return self::createReturn(false, null, '失败任务不存在');
        }
        $payload = json_decode((string)$row['payload'], true);
        $row['job_name'] = is_array($payload) ? QueueMonitorService::resolveJobName($payload) : self::parseJobName((string)$row['payload']);
        $row['monitor_uuid'] = is_array($payload) ? (string)($payload[MonitorDatabase::PAYLOAD_UUID] ?? '') : '';

        return self::createReturn(true, ['item' => $row]);
    }

    /**
     * 重试失败任务：原 payload 重新入队（重新生成 monitor_uuid），并删除失败记录
     *
     * @param array $ids 失败任务ID
     * @return array
     */
    public function retry(array $ids): array
    {
        $ids = self::normalizeIds($ids);
        if (!$ids) {
            return self::createReturn(false, null, '请选择要重试的失败任务');
        }
        if (count($ids) > self::BATCH_LIMIT) {
            return self::createReturn(false, null, '单次最多重试 ' . self::BATCH_LIMIT . ' 条');
        }
        $success = 0;
        $errors = [];
        foreach ($ids as $id) {
            try {
                $this->retryOne($id);
                $success++;
            } catch (Throwable $e) {
                $errors[] = ['id' => $id, 'msg' => $e->getMessage()];
            }
        }
        $msg = '重试成功 ' . $success . ' 条' . ($errors ? '，失败 ' . count($errors) . ' 条' : '');
        if ($errors) {
            $first = $errors[0];
            if ($success === 0 && count($errors) === 1) {
                $msg = '重试失败：' . $first['msg'];
            } else {
                $msg .= '（#' . $first['id'] . ': ' . $first['msg'] . (count($errors) > 1 ? ' 等' : '') . '）';
            }
        }

        return self::createReturn($success > 0 || !$errors, ['success' => $success, 'errors' => $errors], $msg);
    }

    /**
     * 删除失败任务
     *
     * @param array $ids 失败任务ID
     * @return array
     */
    public function delete(array $ids): array
    {
        $ids = self::normalizeIds($ids);
        if (!$ids) {
            return self::createReturn(false, null, '请选择要删除的失败任务');
        }
        if (count($ids) > self::BATCH_LIMIT) {
            return self::createReturn(false, null, '单次最多删除 ' . self::BATCH_LIMIT . ' 条');
        }
        $deleted = Db::name(QueueMonitorStatService::failedTable())->whereIn('id', $ids)->delete();

        return self::createReturn(true, ['deleted' => intval($deleted)], '已删除 ' . intval($deleted) . ' 条');
    }

    /**
     * 重试单个失败任务
     * - 显式拒绝 sync 驱动（避免 Sync::pushRaw() 空实现静默丢弃失败记录）
     * - 同库 database 驱动保持单 DB 事务内 lock -> pushRaw -> 校验返回值 -> delete 原子执行
     * - 外部存储（redis / 跨库 database 等）不在 DB 事务内夹杂不可回滚外部 IO，删除失败记录异常时写补偿日志
     *
     * @param int $id 失败任务ID
     * @return void
     * @throws RuntimeException 任务不存在或无法重试
     */
    protected function retryOne(int $id): void
    {
        $precheckRow = Db::name(QueueMonitorStatService::failedTable())->where('id', $id)->find();
        if (!$precheckRow) {
            throw new RuntimeException('失败任务不存在或已被处理');
        }
        $connection = (string) $precheckRow['connection'];
        if (!config('queue.connections.' . $connection)) {
            throw new RuntimeException('队列连接 ' . $connection . ' 未配置');
        }
        if (self::isSyncConnection($connection)) {
            throw new RuntimeException('队列连接 ' . $connection . ' 为 sync 同步驱动，不支持失败任务重新入队');
        }

        if (self::isSameDatabaseConnection($connection)) {
            Db::transaction(function () use ($id) {
                $row = Db::name(QueueMonitorStatService::failedTable())->where('id', $id)->lock(true)->find();
                if (!$row) {
                    throw new RuntimeException('失败任务不存在或已被处理');
                }
                [$rowConnection, $raw] = $this->prepareRetryRow($row, $id);
                $connector = Queue::connection($rowConnection);
                if ($connector instanceof SyncConnector) {
                    throw new RuntimeException('队列连接 ' . $rowConnection . ' 为 sync 同步驱动，不支持失败任务重新入队');
                }
                $pushResult = $connector->pushRaw($raw, (string) $row['queue']);
                self::assertPushSucceeded($pushResult, $rowConnection);
                $deleted = Db::name(QueueMonitorStatService::failedTable())->where('id', $id)->delete();
                if (!$deleted) {
                    throw new RuntimeException('删除失败任务记录失败');
                }
            });
            return;
        }

        // 外部存储或跨库连接：使用进程内集合 + 跨进程 flock 文件排他锁，确保同一失败记录仅执行一次外部入队
        if (isset(self::$inFlightRetryIds[$id])) {
            throw new RuntimeException('失败任务正在被其他请求重试中，请勿并发重复操作');
        }
        $lockHandle = $this->acquireRetryLock($id);
        self::$inFlightRetryIds[$id] = true;
        try {
            $row = Db::name(QueueMonitorStatService::failedTable())->where('id', $id)->find();
            if (!$row) {
                throw new RuntimeException('失败任务不存在或已被处理');
            }
            [$rowConnection, $raw, $monitorUuid] = $this->prepareRetryRow($row, $id, true);
            $connector = Queue::connection($rowConnection);
            if ($connector instanceof SyncConnector) {
                throw new RuntimeException('队列连接 ' . $rowConnection . ' 为 sync 同步驱动，不支持失败任务重新入队');
            }

            $pushResult = $connector->pushRaw($raw, (string) $row['queue']);
            self::assertPushSucceeded($pushResult, $rowConnection);

            try {
                $deleted = Db::name(QueueMonitorStatService::failedTable())->where('id', $id)->delete();
            } catch (Throwable $e) {
                self::writeCompensationLog('error', $id, $rowConnection, (string) $row['queue'], $monitorUuid, $pushResult, $e->getMessage());
                throw new RuntimeException('任务已重新入队但删除失败记录失败，请核对失败表避免重复重试: ' . $e->getMessage(), 0, $e);
            }

            if (!$deleted) {
                self::writeCompensationLog('warning', $id, $rowConnection, (string) $row['queue'], $monitorUuid, $pushResult, '删除失败任务记录受影响行数为 0（可能已被并发处理）');
                throw new RuntimeException('任务已重新入队，但原失败记录未找到（可能已被并发处理），请核对队列避免重复执行');
            }
        } finally {
            unset(self::$inFlightRetryIds[$id]);
            $this->releaseRetryLock($lockHandle);
        }
    }

    /**
     * 校验失败记录并编码重试 payload
     *
     * @param array $row               失败任务行
     * @param int   $id                失败任务 ID
     * @param bool  $includeMonitorId  是否一并返回 monitor_uuid
     * @return array
     * @throws RuntimeException
     */
    protected function prepareRetryRow(array $row, int $id, bool $includeMonitorId = false): array
    {
        $connection = (string) $row['connection'];
        if (!config('queue.connections.' . $connection)) {
            throw new RuntimeException('队列连接 ' . $connection . ' 未配置');
        }
        if (self::isSyncConnection($connection)) {
            throw new RuntimeException('队列连接 ' . $connection . ' 为 sync 同步驱动，不支持失败任务重新入队');
        }
        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload) || empty($payload['job'])) {
            throw new RuntimeException('任务 payload 无法解析');
        }
        $payload = self::prepareRetryPayload($payload, $id, $connection);
        $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($raw === false) {
            throw new RuntimeException('任务 payload 编码失败');
        }
        if ($includeMonitorId) {
            return [$connection, $raw, (string) ($payload[MonitorDatabase::PAYLOAD_UUID] ?? '')];
        }

        return [$connection, $raw];
    }

    /**
     * 从（可能被截断的）payload 文本中解析任务类名
     *
     * @param string $payload payload 文本
     * @return string
     */
    public static function parseJobName(string $payload): string
    {
        $decoded = json_decode($payload, true);
        if (is_array($decoded)) {
            return QueueMonitorService::resolveJobName($decoded);
        }
        if (preg_match('/"commandName"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $payload, $m)) {
            return (string)json_decode('"' . $m[1] . '"');
        }
        if (preg_match('/"job"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $payload, $m)) {
            $job = (string)json_decode('"' . $m[1] . '"');
            $pos = strpos($job, '@');

            return $pos === false ? $job : substr($job, 0, $pos);
        }

        return '';
    }

    /**
     * 异常摘要：取首行
     *
     * @param string $exception 异常文本
     * @return string
     */
    public static function summarizeException(string $exception): string
    {
        $line = strtok(str_replace("\r", '', $exception), "\n");

        return mb_substr((string)$line, 0, 200);
    }

    /**
     * 归一化 ID 列表
     *
     * @param array $ids ID 列表
     * @return int[]
     */
    private static function normalizeIds(array $ids): array
    {
        $result = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && intval($id) > 0) {
                $result[] = intval($id);
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * 构造人工重试入队的 payload（清零 Redis 等驱动在 payload 中保存的 attempts 计数并刷新监控标识）
     *
     * @param array $payload 原失败任务 payload
     * @param int $failedId 失败记录 ID
     * @param string $connection 队列连接名
     * @return array
     */
    public static function prepareRetryPayload(array $payload, int $failedId, string $connection = ''): array
    {
        if (array_key_exists('attempts', $payload) || ($connection !== '' && self::isRedisConnection($connection))) {
            $payload['attempts'] = 0;
        }
        if ($connection !== '' && self::isRedisConnection($connection) && empty($payload['id'])) {
            $payload['id'] = bin2hex(random_bytes(16));
        }
        $payload = MonitorDatabase::withMonitorFields($payload, true);
        $payload[self::PAYLOAD_RETRIED_FROM] = $failedId;

        return $payload;
    }

    /**
     * 判断队列连接配置是否为 sync 同步驱动（含其子类）
     *
     * @param string $connection 队列连接名
     * @return bool
     */
    protected static function isSyncConnection(string $connection): bool
    {
        $type = (string) config('queue.connections.' . $connection . '.type', '');
        if ($type === '') {
            return false;
        }
        if (strtolower($type) === 'sync') {
            return true;
        }

        return class_exists($type) && is_a($type, SyncConnector::class, true);
    }

    /**
     * 判断目标队列连接是否与当前失败任务表实际使用的默认数据库连接相同（仅此情况可在单 DB 事务内原子执行）
     *
     * @param string $connection 队列连接名
     * @return bool
     */
    protected static function isSameDatabaseConnection(string $connection): bool
    {
        $type = (string) config('queue.connections.' . $connection . '.type', '');
        if ($type === '') {
            return false;
        }
        $isDbDriver = strtolower($type) === 'database'
            || (class_exists($type) && is_a($type, DatabaseConnector::class, true));
        if (!$isDbDriver) {
            return false;
        }

        $defaultDb = (string) config('database.default', '');
        $queueDb = config('queue.connections.' . $connection . '.connection');
        $resolvedQueueDb = ($queueDb === null || $queueDb === '') ? $defaultDb : (string) $queueDb;

        return $resolvedQueueDb !== '' && $defaultDb !== '' && $resolvedQueueDb === $defaultDb;
    }

    /**
     * 获取外部/跨库失败任务重试的跨进程排他锁（固定锚定根 runtime/queue/ 目录）
     *
     * @param int $id 失败任务 ID
     * @return resource
     * @throws RuntimeException
     */
    protected function acquireRetryLock(int $id)
    {
        $lockDir = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'queue';
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0755, true) && !is_dir($lockDir)) {
            throw new RuntimeException('队列重试锁目录不可用，请检查 runtime/queue/ 目录权限');
        }
        $lockPath = $lockDir . DIRECTORY_SEPARATOR . 'retry_failed_' . $id . '.lock';
        $handle = @fopen($lockPath, 'c+');
        if (!is_resource($handle)) {
            throw new RuntimeException('无法打开队列重试锁文件，请检查 runtime/queue/ 目录权限');
        }
        $wouldBlock = 0;
        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);
            if ((int) $wouldBlock === 1) {
                throw new RuntimeException('失败任务正在被其他请求重试中，请勿并发重复操作');
            }
            throw new RuntimeException('获取队列重试互斥锁失败，请稍后重试');
        }

        return $handle;
    }

    /**
     * 释放队列重试排他锁（不删除锁文件避免 inode 竞态）
     *
     * @param resource|mixed $handle 锁文件句柄
     * @return void
     */
    protected function releaseRetryLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 校验 pushRaw() 返回值是否代表真实入队成功
     *
     * @param mixed  $pushResult pushRaw 返回值
     * @param string $connection 队列连接名
     * @return void
     * @throws RuntimeException
     */
    protected static function assertPushSucceeded($pushResult, string $connection): void
    {
        if (empty($pushResult)) {
            throw new RuntimeException('队列连接 ' . $connection . ' 重新入队失败，驱动未返回有效任务标识');
        }
    }

    /**
     * 记录跨存储重试补偿日志（不抛出异常）
     *
     * @param string $level       日志级别（warning/error）
     * @param int    $failedId    失败任务 ID
     * @param string $connection  队列连接名
     * @param string $queue       队列名
     * @param string $monitorUuid 新生成的监控 UUID
     * @param mixed  $pushResult  pushRaw 返回值
     * @param string $reason      原因说明
     * @return void
     */
    private static function writeCompensationLog(
        string $level,
        int $failedId,
        string $connection,
        string $queue,
        string $monitorUuid,
        $pushResult,
        string $reason
    ): void {
        try {
            $context = sprintf(
                '[queue-failed-retry] 跨存储重试后删除失败记录异常 failed_id=%d connection=%s queue=%s monitor_uuid=%s push_result=%s reason=%s',
                $failedId,
                $connection,
                $queue,
                $monitorUuid,
                json_encode($pushResult, JSON_UNESCAPED_UNICODE),
                $reason
            );
            Log::write($context, $level);
        } catch (Throwable $ignored) {
        }
    }

    /**
     * 判断队列连接配置是否为 redis 驱动（含其子类驱动）
     *
     * @param string $connection 队列连接名
     * @return bool
     */
    protected static function isRedisConnection(string $connection): bool
    {
        $type = (string)config('queue.connections.' . $connection . '.type', '');
        if ($type === '') {
            return false;
        }
        if (strtolower($type) === 'redis') {
            return true;
        }

        return class_exists($type) && is_a($type, RedisConnector::class, true);
    }
}
