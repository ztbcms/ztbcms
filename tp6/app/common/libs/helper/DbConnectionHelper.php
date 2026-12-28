<?php

namespace app\common\libs\helper;

use Throwable;

/**
 * 数据库长连接稳定辅助工具（供 Cron / Queue 等异步长进程复用）
 */
class DbConnectionHelper
{
    /**
     * 严格匹配的数据库断线特征文本（避免如 "Error while sending" 等过宽泛关键词误判业务异常）
     */
    const BREAK_MATCH_STRINGS = [
        'server has gone away',
        'no connection to the server',
        'lost connection to mysql server',
        'lost connection to server',
        'is dead or not enabled',
        'error while sending query packet',
        'decryption failed or bad record mac',
        'server closed the connection unexpectedly',
        'ssl connection has been closed unexpectedly',
        'error writing data to the connection',
        'child connection forced to terminate due to client_idle_limit',
        'query_wait_timeout',
        'connection reset by peer',
        'physical connection is not usable',
        'packets out of order. expected',
        'communication link failure',
        'connection is no longer usable',
        'sqlstate[hy000] [2002]',
        'sqlstate[hy000] [2006]',
        'sqlstate[hy000] [2013]',
        'sqlstate[hy000]: general error: 2006',
        'sqlstate[hy000]: general error: 2013',
        'sqlstate[08s01]',
        'sqlstate[08006]',
    ];

    /**
     * 判断异常（含异常链）是否属于数据库连接断开
     * 优先识别 PDO/ThinkORM 结构化 SQLSTATE 与驱动错误码，明确排除 23000/1062 等约束冲突，
     * 避免业务数据中的关键词触发误判重连
     *
     * @param Throwable $exception 捕获到的异常
     * @return bool
     */
    public static function isBreakException(Throwable $exception): bool
    {
        $current = $exception;
        $depth = 0;

        while ($current !== null && $depth < 10) {
            // 1. 若具备 PDO errorInfo，直接基于结构化 SQLSTATE 与驱动错误码判定
            if ($current instanceof \PDOException && is_array($current->errorInfo ?? null)) {
                $sqlState = strtoupper((string) ($current->errorInfo[0] ?? ''));
                $driverCode = isset($current->errorInfo[1]) ? (int) $current->errorInfo[1] : 0;
                if ($sqlState === '23000' || $driverCode === 1062 || $driverCode === 1451 || $driverCode === 1452) {
                    return false;
                }
                if (in_array($driverCode, [2002, 2006, 2013, 4031], true) || in_array($sqlState, ['08S01', '08003', '08006'], true)) {
                    return true;
                }
                // 已有明确非断线 SQLSTATE 时不再对其消息做模糊匹配，避免数据内容包含关键词误判
                if ($sqlState !== '' && $sqlState !== 'HY000') {
                    $current = $current->getPrevious();
                    $depth++;
                    continue;
                }
            }

            // 2. ThinkORM DbException 的 error/data 中通常携带 PDO Status Code
            if (method_exists($current, 'getData')) {
                try {
                    $data = $current->getData();
                    if (is_array($data)) {
                        $pdoStatus = $data['PDO Error Info'] ?? [];
                        if (is_array($pdoStatus)) {
                            $sqlState = strtoupper((string) ($pdoStatus['SQLSTATE'] ?? ''));
                            $driverCode = isset($pdoStatus['Driver Error Code']) ? (int) $pdoStatus['Driver Error Code'] : 0;
                            if ($sqlState === '23000' || in_array($driverCode, [1062, 1451, 1452], true)) {
                                return false;
                            }
                            if (in_array($driverCode, [2002, 2006, 2013, 4031], true) || in_array($sqlState, ['08S01', '08003', '08006'], true)) {
                                return true;
                            }
                            if ($sqlState !== '' && $sqlState !== 'HY000') {
                                $current = $current->getPrevious();
                                $depth++;
                                continue;
                            }
                        }
                    }
                } catch (Throwable $ignored) {
                }
            }

            // 3. 消息文本兜底（先排除明确的完整性约束冲突）
            $message = strtolower($current->getMessage());
            if (
                strpos($message, 'sqlstate[23000]') !== false
                || strpos($message, 'integrity constraint violation') !== false
                || strpos($message, 'duplicate entry') !== false
            ) {
                return false;
            }
            foreach (self::BREAK_MATCH_STRINGS as $needle) {
                if (strpos($message, $needle) !== false) {
                    return true;
                }
            }

            $current = $current->getPrevious();
            $depth++;
        }

        return false;
    }

    /**
     * 检测数据库连接当前是否处于未提交事务中
     *
     * @param mixed $connection ThinkORM 数据库连接实例
     * @return bool
     */
    public static function isInTransaction($connection): bool
    {
        if (!is_object($connection) || !method_exists($connection, 'getPdo')) {
            return false;
        }
        try {
            $pdo = $connection->getPdo();
            return $pdo instanceof \PDO && $pdo->inTransaction();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * 原子回滚连接上悬空未提交的事务并清零 ThinkORM transTimes 计数
     * 若获取 PDO、探测事务状态或回滚本身抛异常，均安全清零 transTimes 并关闭损坏连接
     *
     * @param mixed $connection ThinkORM 数据库连接实例
     * @return void
     */
    public static function rollbackDanglingTransactions($connection): void
    {
        if (!is_object($connection)) {
            return;
        }

        try {
            $pdo = method_exists($connection, 'getPdo') ? $connection->getPdo() : null;
            $inTx = ($pdo instanceof \PDO) && $pdo->inTransaction();
            if ($inTx) {
                $pdo->rollBack();
                $inTx = $pdo->inTransaction();
            }
            if (!$inTx) {
                self::resetTransTimes($connection);
            }
        } catch (Throwable $e) {
            self::resetTransTimes($connection);
            self::closeSafely($connection);
        }
    }

    /**
     * 重置连接事务计数、关闭损坏连接并按需立即重连
     *
     * @param mixed $connection ThinkORM 数据库连接实例
     * @return void
     */
    public static function reconnect($connection): void
    {
        if (!is_object($connection)) {
            return;
        }

        self::resetTransTimes($connection);
        self::closeSafely($connection);

        if (method_exists($connection, 'connect')) {
            $connection->connect();
        }
    }

    /**
     * 执行数据库操作；若触发断线异常则重连并重试一次
     *
     * @param mixed    $connection         ThinkORM 数据库连接实例
     * @param callable $operation          数据库操作回调
     * @param bool     $allowInTransaction 是否允许在存在未提交事务时直接重连重试（仅用于已明确拥有连接清理责任的路径）
     * @return mixed
     * @throws Throwable
     */
    public static function executeWithReconnect($connection, callable $operation, bool $allowInTransaction = false)
    {
        try {
            return $operation();
        } catch (Throwable $e) {
            if (!self::isBreakException($e)) {
                throw $e;
            }
            if (!$allowInTransaction && self::isInTransaction($connection)) {
                throw $e;
            }
            self::reconnect($connection);
            return $operation();
        }
    }

    /**
     * 反射清零 ThinkORM 连接对象的 transTimes 属性
     *
     * @param object $connection ThinkORM 数据库连接实例
     * @return void
     */
    private static function resetTransTimes(object $connection): void
    {
        try {
            $ref = new \ReflectionObject($connection);
            while ($ref !== false) {
                if ($ref->hasProperty('transTimes')) {
                    $prop = $ref->getProperty('transTimes');
                    $prop->setAccessible(true);
                    $prop->setValue($connection, 0);
                    break;
                }
                $ref = $ref->getParentClass();
            }
        } catch (Throwable $ignored) {
        }
    }

    /**
     * 安全关闭连接句柄
     *
     * @param object $connection ThinkORM 数据库连接实例
     * @return void
     */
    private static function closeSafely(object $connection): void
    {
        if (method_exists($connection, 'close')) {
            try {
                $connection->close();
            } catch (Throwable $ignored) {
            }
        }
    }
}
