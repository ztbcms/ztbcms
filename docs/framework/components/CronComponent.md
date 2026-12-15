# 计划任务（Cron）组件文档

本文档面向 ZTBCMS 框架使用者，介绍 Cron 组件的使用方式、开发规范和部署建议。

## 目录

- [概述](#概述)
- [组件能力](#组件能力)
- [快速开始](#快速开始)
- [开发一个 Cron 任务](#开发一个-cron-任务)
- [调度规则说明](#调度规则说明)
- [命令行用法](#命令行用法)
- [HTTP 触发模式](#http-触发模式)
- [数据表说明](#数据表说明)
- [常见问题排查](#常见问题排查)
- [最佳实践](#最佳实践)

## 概述

ZTBCMS 内置了轻量级 Cron 调度能力，用于执行周期性任务（如日志清理、消息处理、下载任务巡检等）。

Cron 组件由以下部分组成：

- 任务定义：`app/<module>/cronscript/*.php`
- 调度命令：`cron:run`、`cron:exec`、`cron:clean`
- 调度入口（HTTP）：`/api/cron/run?cron_secret_key={secret_key}`
- 配置与日志：`cms_cron*` 相关表

## 组件能力

- 支持多种循环类型：`month`、`week`、`day`、`hour`、`now`
- 支持命令行和 HTTP 两种调度入口
- 支持后台可视化管理（启停、密钥、任务列表、运行日志）
- 内置并发锁（`runtime/cron.lock`）避免重复调度
- 自动记录任务执行日志和调度日志

## 快速开始

### 1. 确认安装与启用

1. 已执行 `common` 模块安装 SQL（会创建 `cms_cron`、`cms_cron_log`、`cms_cron_scheduling_log`、`cms_cron_config`）。
2. 后台进入 `系统管理 -> 计划任务`，确认 `启用状态` 为启用。
3. 设置 `secret_key`（HTTP 触发模式需要）。

### 2. 创建任务类

在模块下创建 `cronscript` 目录，例如：`tp6/app/demo/cronscript/SyncOrderScript.php`。

```php
<?php

namespace app\demo\cronscript;

use app\common\cronscript\CronScript;
use think\facade\Log;

class SyncOrderScript extends CronScript
{
    public function run($cronId)
    {
        try {
            // 在这里编写你的业务逻辑
            $count = 0;

            return self::createReturn(true, [
                'cron_id' => $cronId,
                'count' => $count,
            ], '同步完成');
        } catch (\Throwable $e) {
            Log::error('SyncOrderScript 执行失败: ' . $e->getMessage());
            throw $e;
        }
    }
}
```

### 3. 在后台新增计划任务

在 `系统管理 -> 计划任务 -> 任务列表 -> 新增编辑任务` 中配置：

- 任务标题：如“订单同步”
- 执行时间：选择循环类型和时间参数
- 开启计划：选择“开启”
- 执行文件：选择 `app\demo\cronscript\SyncOrderScript`

### 4. 配置系统 Crontab 调度

推荐每分钟触发一次调度器：

```bash
* * * * * cd /path/to/ztbcms/tp6 && php think cron:run >> /tmp/ztbcms-cron.log 2>&1
```

> 建议优先使用命令行模式，稳定性更好。

## 开发一个 Cron 任务

### 目录与命名

- 目录：`tp6/app/<module>/cronscript/`
- 命名：`PascalCase`，如 `CleanDataScript`
- 命名空间：`app\<module>\cronscript`

### 基类与方法

- 推荐继承：`app\common\cronscript\CronScript`
- 必须实现：`run($cronId)`
- 推荐返回：`self::createReturn($status, $data, $msg)`

### 失败判定说明

调度日志与单次任务日志均将以下两类情况记为执行失败并计入 `error_count`：

- 脚本抛出异常或 PHP `\Error`
- 脚本显式返回失败（例如 `return self::createReturn(false, $data, $msg)`、`['status' => false, ...]` 或 `return false`）

为保持向后兼容，仅返回统计数组（不含 `status` 键，如 `['total' => 5, 'success' => 3, 'error' => 2]`）或未返回值的历史脚本仍视为执行成功。

### 任务发现机制

后台“执行文件”下拉框会自动扫描模块下的 `cronscript` 目录。  
新增类后若未显示，先确认：

- 文件路径和命名空间是否正确
- 模块是否已安装/可被系统识别
- 类名是否可自动加载

## 调度规则说明

Cron 任务通过 `loop_type + loop_daytime` 表达循环规则，`loop_daytime` 格式固定为 `日-时-分`。

| loop_type | 含义 | 参数来源（后台） | loop_daytime 示例 |
|---|---|---|---|
| `month` | 每月 | `month_day` + `month_hour` | `15-2-0`（每月15日2点） |
| `week` | 每周 | `week_day` + `week_hour` | `1-10-0`（每周一10点） |
| `day` | 每日 | `day_hour` | `0-3-0`（每天3点） |
| `hour` | 每小时 | `hour_minute` | `0-0-30`（每小时30分） |
| `now` | 每隔 | `now_time` + `now_type` | `0-1-0`（每隔1小时） |

补充说明：

- `week_day` 取值：`0~6`，其中 `0` 表示周日。
- `month_day=99` 表示“每月最后一天”。

## 命令行用法

命令定义在 `tp6/app/common/config/console.php`。

### 启动调度

```bash
cd tp6
php think cron:run
```

可选参数：

```bash
php think cron:run --progress 1
```

`--progress 1` 会输出调度进度信息。

### 执行指定任务

按任务 ID 执行：

```bash
cd tp6
php think cron:exec --id 1
```

按类名执行：

```bash
cd tp6
php think cron:exec --class "app\\common\\cronscript\\DeleteCronLogScript"
```

### 清理锁文件

```bash
cd tp6
php think cron:clean
```

为保持历史命令兼容性保留；调度已采用 `flock` 文件锁机制（进程退出后由操作系统自动释放），该命令不会删除 `cron.lock`。

## HTTP 触发模式

HTTP 入口（支持 `GET` 与 `POST`）：

```text
/api/cron/run?cron_secret_key={secret_key}
```

可用以下方式触发：

```bash
curl --get "https://your-domain/api/cron/run" --data-urlencode "cron_secret_key=你的密钥"
```

返回示例：

```json
{"used_time":2,"msg":"Cron status: finish"}
```

说明：

- 必须显式配置非空 `secret_key` 后才能通过 HTTP 入口触发调度；若配置缺失或为空（含纯空白字符），HTTP 调度会直接拒绝并返回 `Secret key invalidated`（不影响 CLI `php think cron:run` 独立运行）
- `secret_key` 不匹配会返回 `Secret key invalidated`
- 调度被锁定时返回 `Cron is Locked`
- 功能关闭时返回 `Cron status: stop`

### 从旧入口 `/common/cron.index/index` 切换指引

> [!IMPORTANT]
> 随 `#136` 关闭 `common` 应用 Web 入口，原旧入口 `tp6/app/common/controller/cron/Index.php`（`/common/cron.index/index`）已正式移除，访问将返回 `404`。外部调度请切换为独立 HTTP 入口 `/api/cron/run?cron_secret_key={secret_key}`，或在具备服务器 crontab 权限时改用 CLI 命令 `php think cron:run`（推荐，无需配置 HTTP 密钥且不受 Web 超时限制）。

**单调度源切换步骤（切勿长期同时启用新旧两个调度源）：**

1. **推荐切换至 CLI 调度**：确认已停用外部针对 `/common/cron.index/index` 的 HTTP 定时器，在服务器 crontab 中添加：
   ```cron
   * * * * * cd /path/to/ztbcms/tp6 && php think cron:run >> /dev/null 2>&1
   ```
   随后可在后台「系统管理 → 计划任务 → 概况」中清空 `secret_key` 以关闭 HTTP 调度暴露面。
2. **保留 HTTP 调度并切换至新地址**：停用并清理旧定时器 `/common/cron.index/index`，启用指向 `/api/cron/run?cron_secret_key={secret_key}` 的新定时器；观察「调度日志」与「任务日志」确认仅有一条周期调度记录稳定写入。

## 数据表说明

表结构定义位于：`tp6/app/common/install/Common.sql`

| 表名 | 说明 |
|---|---|
| `cms_cron` | 任务定义（执行类、循环规则、下次执行时间） |
| `cms_cron_log` | 单个任务执行日志 |
| `cms_cron_scheduling_log` | 每次调度汇总日志 |
| `cms_cron_config` | 组件配置（是否启用、密钥） |

## 常见问题排查

### 1. 任务不执行

- 检查 `cms_cron_config.enable_cron` 是否为 `1`
- 检查任务是否开启（`isopen=1`）
- 检查 `next_time` 是否小于或等于当前时间
- 检查系统 crontab 是否实际触发 `php think cron:run`

### 2. 提示已锁定

出现 `Cron is Locked` 或 `已存在文件锁 cron.lock` 时：

1. 调度使用 `flock` 排他锁，异常中断后操作系统会自动释放锁，残留 `cron.lock` 文件不会阻塞后续调度
2. 提示锁定表示未能取得调度锁，常见原因是有调度进程正在执行任务，也可能是 `runtime` 目录或锁文件权限异常/路径不可写；请排查对应进程状态及目录文件权限，无需删除 `cron.lock`（`php think cron:clean` 也会保留该锁文件以免引发并发竞态）

### 3. 类找不到

- 检查类名是否完整（如 `app\demo\cronscript\SyncOrderScript`）
- 检查文件名、命名空间与目录是否一致
- 检查自动加载是否正常（必要时执行 `composer dump-autoload`）

### 4. 执行失败但日志显示成功

若脚本返回 `self::createReturn(false, ...)`、`['status' => false, ...]` 或抛出异常/错误，任务日志和调度错误数均会记录为失败。

若历史脚本仅返回统计数组（不含 `status` 键），默认视为执行成功；如需按业务判定失败，请返回包含 `status => false` 的结构或主动抛出异常。

## 最佳实践

- 任务逻辑尽量短小，避免长时间阻塞调度器。
- 保证任务幂等，允许重复触发时结果可控。
- 重任务（大文件下载、批量第三方调用）建议拆到队列组件。
- `cron:run` 建议每分钟触发一次，由组件内部判断哪些任务到期执行。
- 定期清理日志（可使用内置 `DeleteCronLogScript`，配合 `config/cron.php` 的 `delete_log_days`）。
