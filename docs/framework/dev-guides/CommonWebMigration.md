# `common` 管理页迁入 `admin` 路径对照与升级指引

本文档配合 `#136` 迁出 `common` 系统管理页面并关闭 `common` Web 入口使用，提供旧/新 URL、菜单节点与 RBAC 权限节点的权威对照表，以及面向存量站点的幂等升级与回滚脚本用法。

## 一、内置菜单与 RBAC 权限节点对照表

> 菜单主键 `id` 因安装版本与历史迁移顺序而异，执行 `php think admin:migrate-common-menu --dry-run` 会自动输出当前数据库每条记录对应的实际 `菜单 ID`。升级脚本以**原位更新**方式修改 `cms_menu.app / controller / action`，保留原有 `id`、`parentid`、`status`、`listorder`、`remark` 与 `icon`，并同步更新 `cms_access` 中的角色授权记录。

### 1. 顶层目录与计划任务

| 菜单层级路径 | 类型 (`type`) | 展示 (`status`) | 旧路由 (`common`) | 新路由 (`admin`) | 说明 |
| --- | :---: | :---: | --- | --- | --- |
| 系统管理 | `0`（目录） | `1` | `common/cron.dashboard/index`（历史旧版可能为 `common/index/index`） | `admin/cron.dashboard/index` | 顶层目录；`cms_access` 同步更新带菜单 ID 后缀的记录 |
| 系统管理 / 计划任务 | `0`（目录） | `1` | `common/cron.dashboard/index` | `admin/cron.dashboard/index` | 分组目录 |
| 系统管理 / 计划任务 / 概况 | `1`（权限） | `1` | `common/cron.dashboard/index` | `admin/cron.dashboard/index` | 计划任务状态与密钥配置 |
| 系统管理 / 计划任务 / 任务列表 | `1`（权限） | `1` | `common/cron.dashboard/cron` | `admin/cron.dashboard/cron` | 任务列表 |
| 系统管理 / 计划任务 / 新增编辑任务 | `1`（权限） | `0` | `common/cron.dashboard/addOrEditCron` | `admin/cron.dashboard/addOrEditCron` | 新增与编辑任务 |
| 系统管理 / 计划任务 / 执行任务 | `1`（权限） | `0` | `common/cron.dashboard/runAction` | `admin/cron.dashboard/runAction` | 手动立即执行 |
| 系统管理 / 计划任务 / 删除任务 | `1`（权限） | `0` | `common/cron.dashboard/deleteCron` | `admin/cron.dashboard/deleteCron` | 删除任务 |
| 系统管理 / 计划任务 / 调度日志 | `1`（权限） | `0` | `common/cron.dashboard/schedulingLog` | `admin/cron.dashboard/schedulingLog` | 调度日志查询 |
| 系统管理 / 计划任务 / 任务日志 | `1`（权限） | `0` | `common/cron.dashboard/cronLog` | `admin/cron.dashboard/cronLog` | 单任务执行日志 |

### 2. 队列监控

| 菜单层级路径 | 类型 (`type`) | 展示 (`status`) | 旧路由 (`common`) | 新路由 (`admin`) | 说明 |
| --- | :---: | :---: | --- | --- | --- |
| 系统管理 / 队列监控 | `0`（目录） | `1` | `common/queue.dashboard/index` | `admin/queue.dashboard/index` | 分组目录 |
| 系统管理 / 队列监控 / 概况 | `1`（权限） | `1` | `common/queue.dashboard/index` | `admin/queue.dashboard/index` | 实时状态与统计 |
| 系统管理 / 队列监控 / 执行记录 | `1`（权限） | `1` | `common/queue.dashboard/monitorLog` | `admin/queue.dashboard/monitorLog` | 执行记录列表 |
| 系统管理 / 队列监控 / 执行记录详情 | `1`（权限） | `0` | `common/queue.dashboard/monitorDetail` | `admin/queue.dashboard/monitorDetail` | 执行记录详情 |
| 系统管理 / 队列监控 / 失败任务 | `1`（权限） | `1` | `common/queue.dashboard/failedJobs` | `admin/queue.dashboard/failedJobs` | 失败任务列表 |
| 系统管理 / 队列监控 / 失败任务详情 | `1`（权限） | `0` | `common/queue.dashboard/failedJobDetail` | `admin/queue.dashboard/failedJobDetail` | 失败任务详情 |
| 系统管理 / 队列监控 / 重试失败任务 | `1`（权限） | `0` | `common/queue.dashboard/retryFailedJob` | `admin/queue.dashboard/retryFailedJob` | 重试失败任务 |
| 系统管理 / 队列监控 / 删除失败任务 | `1`（权限） | `0` | `common/queue.dashboard/deleteFailedJob` | `admin/queue.dashboard/deleteFailedJob` | 删除失败任务 |

### 3. 上传管理

| 菜单层级路径 | 类型 (`type`) | 展示 (`status`) | 旧路由 (`common`) | 新路由 (`admin`) | 说明 |
| --- | :---: | :---: | --- | --- | --- |
| 系统管理 / 上传管理 | `0`（目录） | `1` | `common/upload.upload/setting` | `admin/upload.upload/setting` | 分组目录 |
| 系统管理 / 上传管理 / 上传配置 | `1`（权限） | `1` | `common/upload.upload/setting` | `admin/upload.upload/setting` | 存储驱动与上传参数配置 |
| 系统管理 / 上传管理 / 附件管理 | `1`（权限） | `1` | `common/upload.upload/attachments` | `admin/upload.upload/attachments` | 附件列表与清理 |
| 系统管理 / 上传管理 / 获取上传凭证 | `1`（权限） | `0` | `common/upload.upload/getUploadToken` | `admin/upload.upload/getUploadToken` | 后台管理员临时上传 JWT |

### 4. 邮件服务与 Redis 管理

| 菜单层级路径 | 类型 (`type`) | 展示 (`status`) | 旧路由 (`common`) | 新路由 (`admin`) | 说明 |
| --- | :---: | :---: | --- | --- | --- |
| 系统管理 / 邮件服务 | `0`（目录） | `1` | `common/email.Email/config` | `admin/email.Email/config` | 分组目录 |
| 系统管理 / 邮件服务 / 配置 | `1`（权限） | `1` | `common/email.Email/config` | `admin/email.Email/config` | SMTP 参数配置 |
| 系统管理 / 邮件服务 / 发送日志 | `1`（权限） | `1` | `common/email.Email/sendLog` | `admin/email.Email/sendLog` | 邮件发送日志 |
| 系统管理 / 邮件服务 / 发送邮件 | `1`（权限） | `0` | `common/email.Email/sendEmail` | `admin/email.Email/sendEmail` | 测试/手动发送邮件 |
| 系统管理 / Redis管理 | `1`（权限） | `1` | `common/redis.Admin/dashboard` | `admin/redis.Admin/dashboard` | Redis 连接概览 |

---

## 二、非菜单内置 Web URL 对照表

以下接口默认不注册在 `cms_menu` 中，若自研模块、后台视图、编辑器弹窗或外部调用方存在硬编码引用，请按表逐项替换：

| 旧 URL / 路由 | 新 URL / 替代方案 | 说明 |
| --- | --- | --- |
| `/common/upload.panel/index` | `/admin/upload.panel/index` | 统一上传/选图弹窗（需后台登录，默认 `$noNeedPermission = ['*']`） |
| `/common/upload.panel/getFilesByGroupIdList` | `/admin/upload.panel/getFilesByGroupIdList` | 上传面板资源列表 |
| `/common/upload.panel/getGalleryGroup` | `/admin/upload.panel/getGalleryGroup` | 上传面板分组列表 |
| `/common/upload.panel/addGalleryGroup` | `/admin/upload.panel/addGalleryGroup` | 上传面板新增分组 |
| `/common/upload.panel/editGalleryGroup` | `/admin/upload.panel/editGalleryGroup` | 上传面板编辑分组 |
| `/common/upload.panel/delGalleryGroup` | `/admin/upload.panel/delGalleryGroup` | 上传面板删除分组 |
| `/common/upload.panel/moveGalleryGroup` | `/admin/upload.panel/moveGalleryGroup` | 上传面板移动分组 |
| `/common/upload.panel/deleteFiles` | `/admin/upload.panel/deleteFiles` | 上传面板删除附件 |
| `/common/cron.index/index?cron_secret_key=...` | `GET /api/cron/run?cron_secret_key=...`（或改用 CLI `php think cron:run`） | **已下线移除**；切换时请先停用旧源再启用新源（详见 [Cron 组件文档](../components/CronComponent.md#从旧入口-commoncronindexindex-切换指引)） |
| `/common/upload.api/getUploadConfig` | `GET /api/upload/config` | **已下线移除**（`#131` 迁至 `api` 应用，详见 [上传组件使用教程](../components/UPLOAD_GUIDE.md#旧客户端迁移与旧入口下线说明)） |
| `/common/upload.api/upload` | `POST /api/upload/file` | **已下线移除**（已迁至 `api` 应用） |
| `/common/upload.api/uploadLocalDirect` | `POST /api/upload/local-direct` | **已下线移除**（已迁至 `api` 应用） |
| `/common/upload.api/getDirectUploadCredential` | `GET /api/upload/credential` | **已下线移除**（已迁至 `api` 应用） |
| `/common/upload.api/saveDirectUploadRecord` | `POST /api/upload/record` | **已下线移除**（已迁至 `api` 应用） |
| `/common/upload.upload/demo` | `/demo/admin.upload/demo` | 已在 `#130` 迁至 `demo` 模块 |
| `/common/upload.upload/directUploadDemo` | `/demo/admin.upload/directUploadDemo` | 已在 `#130` 迁至 `demo` 模块 |

---

## 三、存量站点升级命令与回滚流程

> [!IMPORTANT]
> 本升级脚本面向 `#136` 全部 5 类系统管理页（上传、邮件、Redis、计划任务、队列监控）迁入 `admin` 后的完整发布版本；开发分支分批合入期间请勿对生产库执行中间提交的全量迁移。

所有命令在 `tp6/` 目录下执行。脚本与 `ModuleMenuSynchronizer` 保持一致的路由大小写不敏感匹配与指纹校验规则，并区分 `type = 0`（`cms_access` 带菜单 ID 后缀）与 `type = 1`（精确路由）记录。

### 1. 预览变更（Dry-Run）

```bash
php think admin:migrate-common-menu --dry-run
```

预览阶段不写入任何数据，会逐条展示：
- **内置菜单原位更新**：实际 `菜单 ID`、类型、完整路径、原路由 → 目标路由；
- **角色授权同步**：`UPDATE`（原位改写）、`DELETE_DUPLICATE`（目标路由已存在时的去重合并）及 `PROMOTE_STATUS`（避免丢失有效权限）；
- **冲突项（ERROR）**：若目标路由在同父级或 `type=1` 权限节点中已存在，或存在多条源节点映射到同一目标，脚本将阻断写入，需先人工清理重复菜单后再执行；
- **自定义项（CUSTOM）**：未在内置映射表中的 `common/*` 菜单或角色授权，仅列出报告不修改；
- **通配授权（WILDCARD）**：`%` 或 `common` 下含 `%` 的通配规则，脚本不会擅自改写，请按最小权限原则为对应角色补充授权。

### 2. 执行迁移并保存回滚快照

建议在执行前备份数据库，并通过 `--snapshot` 保存本次受影响菜单与角色授权的原始快照：

```bash
php think admin:migrate-common-menu --force --snapshot=/tmp/ztbcms_common_menu_snapshot.json
```

- 迁移在同一数据库事务内完成，不新增菜单节点，重复执行完全幂等（第二次执行变更数为 0）；
- 为防止误覆盖历史快照，默认拒绝覆盖已存在的 `--snapshot` 文件；确需覆盖时必须显式附加 `--overwrite-snapshot`；
- 提交成功后脚本自动清理 `Rbac` 标签缓存；若缓存清理提示失败，请手工执行 `php think clear` 后再登录后台复核菜单与角色权限。

### 3. 回滚方案

如升级后需要回退代码与菜单权限，支持以下两种回滚方式（同样支持 `--dry-run` 预检）：

**方式 A：按快照精确回滚（推荐，可精确还原历史 `common/index/index`、原始大小写与去重删除的授权行）**

```bash
php think admin:migrate-common-menu --rollback --dry-run --snapshot=/tmp/ztbcms_common_menu_snapshot.json
php think admin:migrate-common-menu --rollback --force --snapshot=/tmp/ztbcms_common_menu_snapshot.json
```

**方式 B：无快照按标准映射逆向回滚**

```bash
php think admin:migrate-common-menu --rollback --dry-run
php think admin:migrate-common-menu --rollback --force
```

回滚后请确认代码版本同步回退并清理缓存，随后复核后台菜单展示与计划任务/上传功能。

---

## 四、旧入口下线与 `common` Web 入口关闭说明

随 `#136` 收口完成，仓库已正式关闭 `common` 应用的 Web 访问能力：

1. **已移除的旧 Web 控制器**
   - `tp6/app/common/controller/upload/Api.php`（`/common/upload.api/*`）：请统一使用 `/api/upload/*`（详见 [上传组件使用教程](../components/UPLOAD_GUIDE.md#旧客户端迁移与旧入口下线说明)）。
   - `tp6/app/common/controller/cron/Index.php`（`/common/cron.index/index`）：请统一使用 `php think cron:run`（推荐）或 `/api/cron/run?cron_secret_key=...`（详见 [Cron 组件文档](../components/CronComponent.md#从旧入口-commoncronindexindex-切换指引)）。
2. **Web 访问封禁配置**
   - `tp6/config/app.php` 已更新为 `'deny_app_list' => demo_enabled() ? ['common'] : ['demo', 'common']`，完整保留 `demo_enabled()` 开关语义；
   - `tp6/app/common/middleware.php` 作为应用级纵深防御兜底，阻止大小写不敏感文件系统或自定义路由映射意外进入 `common` 应用。
3. **保留项说明**
   - `tp6/app/common/controller/AdminController.php` 与 `tp6/app/common/middleware/AdminAuth.php`：作为 `#137` 过渡期 PHP 继承/类引用兼容层继续保留，不作为 Web 控制器暴露；
   - `tp6/app/common/view/tpl_exception.php`：通过 `tp6/config/app.php` 的 `exception_tmpl`（基于 `app()->getBasePath()`）直接渲染，不受 `deny_app_list` 影响；
   - `tp6/app/common/` 下的公共 Service、Model、Helper、CLI Command 与 Queue Subscribe 均不受 Web 封禁影响。
