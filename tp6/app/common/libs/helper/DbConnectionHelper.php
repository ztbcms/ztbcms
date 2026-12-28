<?php

namespace app\common\libs\helper;

use Throwable;

/**
 * 数据库长连接稳定辅助工具（供 Cron / Queue 等异步长进程复用）
 */
class DbConnectionHelper
{
    /**
     * 常见数据库断线特征文本（参考 ThinkORM PDOConnection::$breakMatchStr 与 MySQL 错误码）
     */
    const BREAK_MATCH_STRINGS = [
        'server has gone away',
        'no connection to the server',
        'Lost connection',
        'is dead or not enabled',
        'Error while sending',
        'decryption failed or bad record mac',
        'server closed the connection unexpectedly',
        'SSL connection has been closed unexpectedly',
        'Error writing data to the connection',
        'child connection forced to terminate due to client_idle_limit',
        'query_wait_timeout',
        'reset by peer',
        'Physical connection is not usable',
        'Packets out of order. Expected',
        'Communication link failure',
        'connection is no longer usable',
        'SQLSTATE[HY000] [2002]',
        'SQLSTATE[HY000] [2006]',
        'SQLSTATE[HY000] [2013]',
    ];

    /**
     * 判断异常（含异常链）是否属于数据库连接断开
     *
     * @param Throwable $exception 捕获到的异常
     * @return bool
     */
    public static function isBreakException(Throwable $exception): bool
    {
        $current = $exception;
        $depth = 0;

        while ($current !== null && $depth < 10) {
            $message = $current->getMessage();
            foreach (self::BREAK_MATCH_STRINGS as $needle) {
                if (stripos($message, $needle) !== false) {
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
     * 若回滚本身因断线报错，仍安全清零 transTimes 并关闭损坏连接
     *
     * @param mixed $connection ThinkORM 数据库连接实例
     * @return void
     */
    public static function rollbackDanglingTransactions($connection): void
    {
        if (!is_object($connection)) {
            return;
        }

        $pdo = null;
        if (method_exists($connection, 'getPdo')) {
            try {
                $pdo = $connection->getPdo();
            } catch (Throwable $e) {
                self::resetTransTimes($connection);
                self::closeSafely($connection);
                return;
            }
        }

        if ($pdo instanceof \PDO && $pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable $e) {
                self::resetTransTimes($connection);
                self::closeSafely($connection);
                return;
            }
        }

        if (!($pdo instanceof \PDO) || !$pdo->inTransaction()) {
            self::resetTransTimes($connection);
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
     * @param bool     $allowInTransaction 是否允许在存在未提交事务时直接重连重试（用于监控中断收口）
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
