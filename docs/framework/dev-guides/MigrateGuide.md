# ThinkPHP 数据库迁移指南

本文说明 ZTBCMS 中 `php think migrate:*` 的项目目录约定、表前缀规则、完整操作链路以及目标版本与断点对回滚的影响。命令入口速查见 [php think 命令速查](./ThinkCommand.md#数据库迁移migrate)，通用命令行参数可通过 `php think migrate:<子命令> --help` 查看。

## 1. 目录与表前缀约定

- **执行目录**：所有迁移命令必须在 `tp6/` 目录下执行（`cd tp6`）。
- **迁移文件目录**：`tp6/database/migrations/`，文件名格式为 `{YYYYMMDDHHMMSS}_{snake_case_name}.php`。
- **迁移记录表**：默认表名来自 `database.migration_table`（当前项目未单独覆盖，默认为 `migrations`），实际建表会自动拼接当前数据库连接的 `prefix`，即 `{DB_PREFIX}migrations`（实现见 `topthink/think-migration` 的 `Command.php`）。
- **业务表前缀**：在迁移脚本中调用 `$this->table('cron_log')`、`$this->hasTable('cron_log')` 时**不要手工拼接表前缀**，迁移组件会自动附加 `database.connections.<default>.prefix`。

## 2. 完整流程示例（以仓库真实迁移为例）

以仓库中的真实迁移 [20261203000000_widen_cron_log_cron_id_unsigned.php](../../../tp6/database/migrations/20261203000000_widen_cron_log_cron_id_unsigned.php) 为例，串联从创建到回滚的完整步骤：

### 步骤 1：创建迁移文件

新增迁移时使用唯一的大驼峰类名（仓库中已存在的 `WidenCronLogCronIdUnsigned` 无需重复创建，同名会触发类名已存在异常）：

```bash
cd tp6
php think migrate:create YourUniqueMigrationName
```

命令会在 `tp6/database/migrations/` 下生成带 14 位时间戳前缀的迁移类文件（以仓库已有示例 `20261203000000_widen_cron_log_cron_id_unsigned.php` 为参考格式）。

### 步骤 2：编写迁移逻辑

简单可逆结构变更可使用 `change()`；涉及列类型调整、数据校验或幂等防御检查（如先判断表/列存在）时，推荐显式编写 `up()` 与 `down()`，例如：

```php
<?php

use think\migration\Migrator;

class WidenCronLogCronIdUnsigned extends Migrator
{
    public function up()
    {
        if (!$this->hasTable('cron_log')) {
            return;
        }
        $table = $this->table('cron_log');
        if (!$table->hasColumn('cron_id')) {
            return;
        }
        $table->changeColumn('cron_id', 'integer', [
            'limit'   => 10,
            'signed'  => false,
            'null'    => false,
            'comment' => '计划任务ID',
        ])->update();
    }

    public function down()
    {
        if (!$this->hasTable('cron_log')) {
            return;
        }
        $table = $this->table('cron_log');
        if (!$table->hasColumn('cron_id')) {
            return;
        }
        $table->changeColumn('cron_id', 'integer', [
            'limit'   => 11,
            'signed'  => true,
            'null'    => false,
            'comment' => '计划任务ID',
        ])->update();
    }
}
```

> 编写要点：建表使用 `create()`，改表使用 `update()`；在 `down()` 中保持与 `up()` 对应的可逆逻辑，避免回滚破坏线上数据。

### 步骤 3：查看状态与执行迁移

在独立测试数据库中（假设当前最新已执行版本早于示例版本，例如停留在前序版本 `20261128000000`），可按目标版本执行到示例迁移并核对状态：

```bash
# 查看待执行（down）与已执行（up）的迁移列表
php think migrate:status

# 迁移到示例版本 20261203000000（日常发布全量迁移直接执行 php think migrate:run）
php think migrate:run -t 20261203000000

# 再次核对状态，确认 20261203000000 已变为 up
php think migrate:status
```

### 步骤 4：按需回滚并复核

当 `20261203000000` 为当前最高已执行版本时，无参数回滚会撤销该版本：

```bash
# 回滚最近一次已执行迁移（若已执行更高版本如 20261203010000，则默认回滚最高版本）
php think migrate:rollback

# 核对 20261203000000 已回到 down
php think migrate:status
```

## 3. 目标版本（`-t`）与断点（`breakpoint`）对回滚的影响

### 目标版本行为

| 命令 | 回滚范围与边界 |
|---|---|
| `php think migrate:rollback` | 仅回滚**最近一次**已执行迁移 |
| `php think migrate:rollback -t 20261203000000` | 回滚所有**晚于** `20261203000000` 的已执行迁移，**保留**该版本及其之前的迁移处于 `up` 状态 |
| `php think migrate:rollback -t 0` | 回滚**全部**已执行迁移（受断点保护，除非附加 `-f`） |

源码校验顺序注意（`Rollback.php`）：

- 若 `-t` 等于当前最新已执行版本，命令会提示 `No migrations to rollback` 并退出。
- 若 `-t` **早于首个已执行迁移版本**（哪怕该版本号并不存在于迁移文件中，如首个版本为 `20261105000000` 时传入 `20260101000000`），组件会先将其归为 `0`，在无断点拦截时触发**全部回滚**。
- 仅当 `-t` 非 `0`、不早于首个已执行版本且不在迁移文件列表中时，命令才会报错 `Target version (...) not found` 并中止。

### 断点保护行为

生产发布关键版本后，可设置断点防止 `migrate:rollback` 误操作将历史变更一并回滚：

```bash
# 对指定已执行版本切换断点（再次执行同一版本即取消断点；不传 -t 默认针对最近一次已执行版本）
php think migrate:breakpoint -t 20261203000000

# 清除全部断点（不可与 -t 同时使用）
php think migrate:breakpoint -r
```

- 不能对未执行（`down`）的迁移设置断点。
- `migrate:rollback` 逆序执行回滚时，一旦遇到设置了断点的版本，会输出 `Breakpoint reached. Further rollbacks inhibited.` 并**停止回滚**（不会回滚该断点版本及更早版本）。
- 仅在 `migrate:rollback` 显式传入 `-f` / `--force`（如 `php think migrate:rollback -t 20261128000000 -f`）时，才会忽略断点继续向前回滚。
- **注意**：断点保护仅对 `migrate:rollback` 生效；若对 `migrate:run -t <更早版本>` 指定低于当前已执行版本的目标，组件会直接执行降级且**不检查断点**，请勿使用 `migrate:run -t` 替代 `migrate:rollback`。

## 4. 状态排查要点

- `up` / `down`：分别表示已执行与未执行；已设断点的版本会显示 `BREAKPOINT SET`。
- `** MISSING **`：表示 `{DB_PREFIX}migrations` 表中记录了该版本已执行，但 `tp6/database/migrations/` 目录中已找不到对应迁移文件。遇到该提示时不要盲目执行回滚，应先核对历史提交补回迁移文件或确认线上库表状态。
