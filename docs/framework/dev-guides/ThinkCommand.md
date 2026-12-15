# php think 命令速查

所有命令在 `tp6/` 目录下执行，格式为 `php think <command>`。使用 `php think list` 查看完整命令列表，`php think <command> --help` 查看各命令的完整选项与帮助。

## 系统安装与环境检测

详见 [安装框架](../get-started/GetStart.md)。

| 命令 | 说明 |
|------|------|
| `php think ztbcms:install --checkEnv` | 仅检测安装环境依赖并输出报告（不修改数据库与配置） |
| `php think ztbcms:install` | 交互式安装 ZTBCMS（`-f` 静默无交互安装，`--overwrite` 覆盖已有安装） |

## 常用命令

| 命令 | 说明 |
|------|------|
| `php think run` | 使用 PHP 内置服务器启动项目 |
| `php think version` | 显示 ThinkPHP 框架版本 |
| `php think clear` | 清除 runtime 缓存文件 |
| `php think build` | 构建应用目录 |

## 代码生成（make）

| 命令 | 说明 |
|------|------|
| `php think make:controller <app>@<Name>` | 创建控制器类 |
| `php think make:model <app>@<Name>` | 创建模型类 |
| `php think make:service <app>@<Name>` | 创建 Service 类 |
| `php think make:validate <app>@<Name>` | 创建验证器类 |
| `php think make:middleware <Name>` | 创建中间件类 |
| `php think make:command <Name>` | 创建自定义命令类 |
| `php think make:event <Name>` | 创建事件类 |
| `php think make:listener <Name>` | 创建事件监听器类 |
| `php think make:subscribe <Name>` | 创建事件订阅者类 |

## 数据库迁移（migrate）

详细流程、表前缀规则与断点回滚行为见 [数据库迁移指南](./MigrateGuide.md)。

| 命令 | 说明 |
|------|------|
| `php think migrate:create <MigrationName>` | 创建新的迁移文件 |
| `php think migrate:run` | 执行未运行的数据库迁移 |
| `php think migrate:rollback` | 回滚最近一次或指定版本的迁移 |
| `php think migrate:status` | 查看迁移执行状态 |
| `php think migrate:breakpoint` | 设置或清除回滚断点 |

## 数据填充（seed）

| 命令 | 说明 |
|------|------|
| `php think seed:create <SeederName>` | 创建数据填充文件 |
| `php think seed:run` | 运行数据填充 |

## 队列（queue）

详见 [队列任务指南](../components/QueueComponent.md)。

| 命令 | 说明 |
|------|------|
| `php think queue:work` | 以常驻进程（daemon）模式持续监听并消费队列任务 |
| `php think queue:work --once` | 仅处理队列中的下一个任务后即退出 |
| `php think queue:listen` | 以监听模式持续拉起子进程处理队列任务 |
| `php think queue:restart` | 通知常驻队列 worker 在当前任务结束后退出（由进程管理器如 Supervisor 重新拉起） |
| `php think queue:failed` | 列出所有失败的队列任务 |
| `php think queue:retry <id>` | 重试指定的失败任务 |
| `php think queue:flush` | 清空所有失败的队列任务 |
| `php think queue:forget <id>` | 删除指定的失败任务 |
| `php think queue:table` | 创建队列任务表的迁移文件 |
| `php think queue:failed-table` | 创建失败任务表的迁移文件 |

## 计划任务（cron）

详见 [计划任务指南](../components/CronComponent.md)。

| 命令 | 说明 |
|------|------|
| `php think cron:run` | 启动计划任务调度 |
| `php think cron:exec` | 执行指定的计划任务 |
| `php think cron:clean` | 计划任务清理（保留调度锁文件，兼容命令） |

## 模块管理（module）

详细安装、卸载与菜单同步规则见 [模块开发文档](../architecture/ModuleDevelopment.md#已安装模块菜单同步)。

| 命令 | 说明 |
|------|------|
| `php think module:list` | 列出所有本地模块及安装状态 |
| `php think module:install <module_name>` | 安装指定模块 |
| `php think module:menu-sync <module_name> [--dry-run\|--force]` | 预览或同步已安装模块的 `install/Menu.php` 菜单配置 |
| `php think module:uninstall <module_name> [--force]` | 卸载指定模块 |
| `php think admin:migrate-common-menu [--dry-run\|--force] [--rollback] [--snapshot=<path>]` | 预览、原位迁移或回滚 `common` 内置管理菜单与角色授权（详见 [升级指引](./CommonWebMigration.md)） |

## 其他

| 命令 | 说明 |
|------|------|
| `php think route:list` | 显示路由列表 |
| `php think optimize:route` | 生成路由缓存 |
| `php think optimize:schema` | 生成数据库表结构缓存 |
| `php think service:discover` | 发现并注册服务 |
| `php think vendor:publish` | 发布扩展包资源文件 |
| `php think factory:create` | 创建模型工厂 |
