# 队列任务组件

本文档介绍 ZTBCMS 中队列任务的配置、开发规范、内置示例与运维部署。业务项目专属队列任务说明请按 [文档分工](../../README.md) 放在 `docs/project/`。

## 目录

- [概述](#概述)
- [配置说明](#配置说明)
- [快速开始](#快速开始)
- [队列任务开发](#队列任务开发)
- [仓库队列任务示例](#仓库队列任务示例)
- [队列命令](#队列命令)
- [事件监听与队列监控](#事件监听与队列监控)
- [运维部署](#运维部署)
- [常见问题排查](#常见问题排查)
- [最佳实践](#最佳实践)

## 概述

ZTBCMS 基于 ThinkPHP 6 的 `think-queue` 组件实现队列功能，任务类统一继承 `app\common\libs\queue\BaseQueueJob`。

### 支持的驱动

| 驱动 | 说明 | 适用场景 |
|------|------|----------|
| **sync** | 同步执行 | 开发调试 |
| **database** | 数据库存储（默认） | 中小规模部署（支持队列监控） |
| **redis** | Redis 存储 | 高吞吐生产环境 |

### 工作流程

```text
业务代码调用 Queue::push()
         ↓
任务数据存入队列（数据库/Redis）
         ↓
队列 Worker 进程取出任务
         ↓
执行任务的 fire() 方法
         ↓
成功：调用 $job->delete() 删除任务
失败：调用 $job->release() 延迟重试，或抛异常交由框架按 tries 重试
超过重试次数：调用 failed() 回调并记录失败任务表
```

## 配置说明

### 队列配置文件

完整配置见 [tp6/config/queue.php](../../../tp6/config/queue.php)：

- 默认驱动：`env('queue.driver', 'database')`
- `database` 连接使用自定义驱动 `\app\common\libs\queue\connector\MonitorDatabase::class`，任务表默认为 `queue_jobs`，`retry_after` 默认 `180` 秒（**必须大于 worker 的 `--timeout`**）
- `failed` 失败任务表默认为 `queue_failed_jobs`
- `monitor` 队列监控默认开启（仅支持 `database` 驱动，受 `queue.monitor_enable` 控制，执行记录表为 `queue_monitor`）

### 数据库表结构

表结构定义位于 [tp6/app/common/install/Common.sql](../../../tp6/app/common/install/Common.sql)：

| 表名 | 说明 |
|------|------|
| `cms_queue_jobs` | 队列任务表 |
| `cms_queue_failed_jobs` | 失败任务表 |
| `cms_queue_monitor` | 队列执行监控记录表 |

> 安装时会自动将 `cms_` 替换为实际表前缀（`DB_PREFIX`）。

### 环境变量配置

在 `tp6/.env` 中使用 ThinkPHP INI 分组配置（参见 [tp6/.env.example](../../../tp6/.env.example)）：

```ini
[queue]
driver=database
# 可选：任务重新领取超时（秒，须大于 worker --timeout）
# retry_after=180
# 可选：是否启用队列监控（仅 database 驱动）
# monitor_enable=true

# 切换为 redis 驱动时配置
[redis]
host=127.0.0.1
port=6379
password=
database=0
timeout=5
```

## 快速开始

### 1. 创建队列任务类

在模块的 `job/` 目录下创建任务类，继承 `app\common\libs\queue\BaseQueueJob`：

```php
<?php

namespace app\yourmodule\job;

use app\common\libs\queue\BaseQueueJob;
use think\facade\Log;
use think\queue\Job;

class YourJob extends BaseQueueJob
{
    // 队列名称（建议使用常量定义）
    public const QUEUE_NAME = 'YourQueueName';

    // 默认最大尝试次数（含首次执行；MonitorDatabase 会自动注入 payload['maxTries']）
    public const MAX_TRIES = 3;

    // 异常延迟重试秒数
    private const RETRY_DELAY = 5;

    /**
     * 任务执行
     */
    public function fire(Job $job, $data)
    {
        try {
            // 执行业务逻辑
            $this->doSomething($data);

            // 成功后删除任务（必须调用）
            $job->delete();
        } catch (\Throwable $e) {
            Log::error('任务执行异常: ' . $e->getMessage());

            // 未达尝试上限时按需延迟释放，并重新抛出异常以触发队列监控与最终失败处理
            $maxTries = $job->maxTries();
            if ($maxTries !== null && intval($maxTries) > 0 && $job->attempts() < intval($maxTries)) {
                $job->release(self::RETRY_DELAY);
            }
            throw $e;
        }
    }

    /**
     * 任务最终失败回调（达到最大尝试次数并抛出异常后由框架触发）
     */
    public function failed($data)
    {
        Log::error('任务最终失败', ['data' => $data]);
    }

    private function doSomething($data)
    {
        // 业务逻辑
    }
}
```

### 2. 推送任务到队列

```php
use think\facade\Queue;
use app\yourmodule\job\YourJob;

// 立即推送任务
Queue::push(YourJob::class, [
    'param1' => 'value1',
    'param2' => 'value2',
], YourJob::QUEUE_NAME);

// 延迟推送（延迟 60 秒执行）
Queue::later(60, YourJob::class, [
    'param1' => 'value1',
], YourJob::QUEUE_NAME);
```

### 3. 启动队列消费

```bash
cd tp6

# 生产常用：常驻进程持续消费
php think queue:work --queue YourQueueName --sleep 3 --tries 3

# 开发调试：监听子进程模式（带详细输出）
php think queue:listen --queue YourQueueName --sleep 3 -vvv
```

> **注意**：任务执行成功后必须调用 `$job->delete()`，否则会反复被重新消费直到超过重试次数。

## 队列任务开发

### 基类说明

所有队列任务统一继承 [tp6/app/common/libs/queue/BaseQueueJob.php](../../../tp6/app/common/libs/queue/BaseQueueJob.php)：

```php
abstract class BaseQueueJob
{
    /**
     * 任务执行
     * 如果任务执行成功后，务必删除任务，否则任务会重复执行
     */
    abstract function fire(Job $job, $data);

    /**
     * 任务达到最大重试次数后，失败回调
     */
    abstract function failed($data);
}
```

### Job 对象常用方法

| 方法 | 说明 |
|------|------|
| `$job->delete()` | 删除任务（任务成功后必须调用） |
| `$job->release($delay)` | 重新发布任务，可设置延迟秒数 |
| `$job->attempts()` | 获取当前尝试次数 |
| `$job->getJobId()` | 获取任务 ID |
| `$job->getQueue()` | 获取队列名称 |

## 仓库队列任务示例

### 下载中心任务（`downloader` 可选模块）

> **前置条件**：`downloader` 为可选模块，使用前需先在后台「模块 → 本地模块」或执行 `cd tp6 && php think module:install downloader` 完成安装（详见 [下载中心组件](./DownloaderComponent.md)）。

| 属性 | 值 |
|------|------|
| 任务类 | [tp6/app/downloader/job/ImplementDownloaderTaskJob.php](../../../tp6/app/downloader/job/ImplementDownloaderTaskJob.php) |
| 队列名 | `downloader` |
| 触发入口 | `tp6/app/downloader/service/DownloaderService.php` |
| 重试策略 | 默认 `database` 驱动下最多尝试 `3` 次（`MAX_TRIES = 3`，含首次执行），异常时最多延迟重试 `2` 次、每次间隔 `5` 秒（`RETRY_DELAY = 5`）；第 3 次仍抛出异常时由框架记录失败任务并触发 `failed()` 回调 |

启动命令（在 `tp6/` 目录下执行）：

```bash
php think queue:work --queue downloader --sleep 3 --tries 3
```

## 队列命令

所有队列命令在 `tp6/` 目录下执行，完整参数可通过 `php think queue:<子命令> --help` 查看，亦见 [php think 命令速查](../dev-guides/ThinkCommand.md#队列queue)。

```bash
cd tp6

# 常驻进程消费指定队列（推荐生产使用）
php think queue:work \
    --queue downloader \
    --sleep 3 \
    --timeout 60 \
    --tries 3 \
    --delay 5

# 仅消费队列中的下一个任务后即退出
php think queue:work --queue downloader --once

# 开发调试监听模式（显示详细日志）
php think queue:listen --queue downloader --sleep 3 -vvv
```

常用管理命令：

| 命令 | 说明 |
|------|------|
| `php think queue:work` | 以常驻进程（daemon）模式持续监听并消费队列任务 |
| `php think queue:work --once` | 仅处理队列中的下一个任务后即退出 |
| `php think queue:listen` | 以监听模式持续拉起子进程处理队列任务 |
| `php think queue:restart` | 通知常驻 worker 在当前任务结束后退出（由进程管理器重新拉起） |
| `php think queue:failed` | 列出所有失败的队列任务 |
| `php think queue:retry <id>` | 重试指定的失败任务（传 `all` 可重试全部） |
| `php think queue:forget <id>` | 删除指定的失败任务 |
| `php think queue:flush` | 清空所有失败的队列任务 |
| `php think queue:table` | 创建队列任务表的迁移文件 |
| `php think queue:failed-table` | 创建失败任务表的迁移文件 |

## 事件监听与队列监控

### 事件订阅

框架已在 [tp6/app/event.php](../../../tp6/app/event.php) 中注册 [QueueSubscribe](../../../tp6/app/common/subscribe/queue/QueueSubscribe.php)，订阅以下 5 个 `think-queue` 生命周期事件：

| 事件 | 方法 | 说明 |
|------|------|------|
| `JobProcessing` | `onJobProcessing` | 任务开始执行 |
| `JobProcessed` | `onJobProcessed` | 任务执行完成 |
| `JobFailed` | `onJobFailed` | 任务达到上限最终失败 |
| `JobExceptionOccurred` | `onJobExceptionOccurred` | 任务执行抛出异常 |
| `WorkerStopping` | `onWorkerStopping` | Worker 进程退出（含超时强杀处理） |

`QueueSubscribe` 已内置对接 `QueueMonitorService`，在 CLI worker 进程中自动向 `cms_queue_monitor` 记录每次任务执行与耗时，无需在业务任务中重复埋点。

### 队列监控（管理后台）

管理后台入口：**系统管理 → 队列监控**（`common/queue.dashboard/index`，仅支持 `database` 驱动）：

- **概况**：按所选 `database` 连接实时统计待执行、延迟中、执行中、疑似卡死（`reserve_time` 超过 `retry_after`）及最长等待时间；展示区间吞吐量趋势、按任务类的成功率与平均/P95/最大耗时、活跃 Worker。
- **执行记录**：每次任务尝试一条记录，通过 `MonitorDatabase` 注入的 `monitor_uuid` 串联同一任务的多次重试链路。
- **失败任务**：查看异常堆栈与 payload，支持单个或批量重试、删除。
- **数据维护**：计划任务 `QueueMonitorCleanScript`（按 `queue.monitor.keep_days` 清理过期记录）与 `QueueMonitorLostScript`（将超时未结束的 `running` 记录标记为 `lost`）。

## 运维部署

以下示例以已安装可选模块 `downloader` 的 `downloader` 队列为例（实际项目可替换为自定义队列名）：

### Supervisor 配置

```ini
[program:ztbcms-queue-downloader]
process_name=%(program_name)s_%(process_num)02d
command=php /path/to/ztbcms/tp6/think queue:work --queue downloader --sleep 3 --tries 3
directory=/path/to/ztbcms/tp6
autostart=true
autorestart=true
user=www
numprocs=1
redirect_stderr=true
stdout_logfile=/path/to/ztbcms/tp6/runtime/log/queue-downloader.log
```

### systemd 配置

```ini
[Unit]
Description=ztbcms queue worker (downloader)
After=network.target

[Service]
Type=simple
WorkingDirectory=/path/to/ztbcms/tp6
ExecStart=/usr/bin/php /path/to/ztbcms/tp6/think queue:work --queue downloader --sleep 3 --tries 3
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

> 建议按队列名称拆分为独立常驻进程，便于资源隔离与排障；发布新代码后执行 `php think queue:restart` 让常驻 worker 优雅退出并由进程管理器拉起新进程。

## 常见问题排查

| 问题 | 排查方向 |
|------|----------|
| 队列未执行 | 确认 worker 是否启动，检查 `queue_jobs` 表是否有积压任务及 `--queue` 名称是否匹配 |
| 任务执行失败 | 检查 `queue_failed_jobs` 表、后台队列监控异常堆栈及任务类的 `failed()` 日志 |
| 任务重复执行 | 确认 `fire()` 成功后调用了 `$job->delete()`，且 `queue.php` 的 `retry_after` 大于 worker `--timeout` |
| Worker 异常退出 | 检查 Supervisor / systemd 日志，确认进程管理器配置了自动重启 |

## 最佳实践

1. **任务幂等与原子**：单个任务聚焦单一职责，确保重复投递或重试不会产生副作用；无效参数在入口处尽早校验并删除任务。
2. **只传主键 ID，不传大对象**：推送 payload 时仅传业务主键（如 `['order_id' => $orderId]`），在 `fire()` 中回表查最新状态，避免序列化大对象或消费到过期数据。
3. **区分可重试与不可恢复异常**：网络抖动等临时异常使用延迟重试（或指数退避），参数非法/记录已删除等不可恢复错误直接记录日志并调用 `$job->delete()`。
4. **队列命名与隔离**：使用语义化常量定义队列名（如 `downloader`、`OrderProcess`），耗时长或高并发的业务独立队列与独立 worker 进程。
