# ZTBCMS 路由开发指南

本文说明 ZTBCMS 多应用模式下的请求分发顺序、应用级自定义路由位置、默认路由与全局路由的关系，以及路由排查步骤。业务项目专属路由说明请按 [文档分工](../../README.md) 放在 `docs/project/`。

## 1. 路由结构与核心配置

ZTBCMS 采用 ThinkPHP 6 多应用结构，本仓库已跟踪的应用位于 `tp6/app/` 下（`admin`、`api`、`common`、`demo`、`downloader`、`home`、`install`）。

关键配置文件与目录：

- [tp6/config/app.php](../../../tp6/config/app.php)：控制多应用解析与回退行为：
  - `'with_route' => true`：开启路由
  - `'auto_multi_app' => true`：自动按 URL 首段匹配 `tp6/app/{应用名}/`
  - `'app_express' => true`：URL 首段未命中有效应用目录时，自动回退到 `default_app`（`'home'`）
  - `'deny_app_list' => demo_enabled() ? ['common'] : ['demo', 'common']`：禁止 Web 直接访问的应用列表（永久禁止 `common` Web 入口，默认同时关闭 `demo`）
- [tp6/config/route.php](../../../tp6/config/route.php)：`'url_route_must' => false`，未命中自定义路由时允许继续按默认控制器规则 `/应用/控制器/操作` 解析
- `tp6/app/{应用名}/route/*.php`：**应用级自定义路由目录**（主要编写位置，按平级 `*.php` 加载，不递归子目录）
- `tp6/route/*.php`：根目录全局路由目录（仓库已移除 ThinkPHP 示例路由，多应用请求进入具体应用后会切换加载该应用自己的 `route/` 目录）

## 2. 请求分发与默认应用回退

当 HTTP 请求到达后，框架按 **“URL 首段 → 匹配应用目录（排除 `deny_app_list`）→ 加载该应用 `route/*.php` → 未命中显式路由时回退默认控制器解析”** 处理：

| 请求路径 | 命中应用 | 加载的路由文件 | 解析说明 |
|---|---|---|---|
| `POST /api/upload/file` | `api` | `tp6/app/api/route/*.php` | 首段 `api` 对应 `tp6/app/api/`，命中 `app.php` 中的 `Route::post('upload/file', 'Upload/upload')` |
| `GET /admin/login/index` | `admin` | `tp6/app/admin/route/*.php`（若存在） | 首段 `admin` 对应 `tp6/app/admin/`，无显式路由时按默认路由解析到 `app\admin\controller\Login::index()` |
| `GET /hello` | `home`（回退） | `tp6/app/home/route/*.php` | `tp6/app/hello/` 不存在且 `app_express = true`，自动回退至默认应用 `home` |
| `GET /demo/...` | 被拦截（404） | 不加载 | 仅在 `APP_DEBUG=true` 且 `DEMO_ENABLED=true` 时允许访问，其他情况下 `demo` 位于 `deny_app_list` 中 |
| `GET /common/...` | 被拦截（404） | 不加载 | `common` 仅承载公共代码、CLI 命令与共享模板，永久位于 `deny_app_list` 中并配合应用级中间件兜底拦截 |

### 默认应用回退实例（`/hello`）

若要让前台直接响应 `/hello` 与 `/hello/world`，因为 `tp6/app/hello/` 不存在且 `app_express = true`，请求会回退到默认应用 `home`，因此路由必须写在 `home` 应用目录而不是根目录 `tp6/route/`：

1. 创建 `tp6/app/home/route/app.php`：

```php
<?php

use think\facade\Route;

// 目标为当前应用（home）下的控制器/方法，无需再写 home/ 前缀
Route::get('hello/[:name]', 'Index/hello');
```

2. 在 `tp6/app/home/controller/Index.php` 中补充 `hello()` 方法：

```php
public function hello(string $name = 'ThinkPHP6')
{
    return 'hello, ' . $name . '!';
}
```

## 3. 应用级自定义路由实践（以 `api` 应用为例）

仓库中 `api` 应用已使用显式路由集中管理公共上传接口，见 [tp6/app/api/route/app.php](../../../tp6/app/api/route/app.php)：

```php
<?php

use think\facade\Route;

Route::get('upload/config', 'Upload/getUploadConfig')->completeMatch();
Route::post('upload/file', 'Upload/upload')->completeMatch();
Route::post('upload/local-direct', 'Upload/uploadLocalDirect')->completeMatch();
Route::get('upload/credential', 'Upload/getDirectUploadCredential')->completeMatch();
Route::post('upload/record', 'Upload/saveDirectUploadRecord')->completeMatch();

// 阻止未匹配的上传请求回退到自动控制器分发
Route::any('upload/<path>', function () {
    abort(404, '上传接口不存在');
})->pattern(['path' => '.+']);
```

常用路由语法速览：

```php
// 1. 多方法与参数约束
Route::rule('profile', 'User/profile', 'GET|POST');
Route::get('article/:id', 'Content/detail')->pattern(['id' => '\d+']);

// 2. 路由分组（注意分组前缀勿与已有 tp6/app/<其他应用名>/ 重名，以免被多应用提前截获）
Route::group('v1', function () {
    Route::get('ping', 'Common/ping');
});

// 3. 简单闭包路由（仅建议用于兜底或轻量探针）
Route::get('health', function () {
    return 'ok';
});
```

### 路由分工与命名约定

- **后台管理页 / 内部模块页**：默认路由 `/应用/控制器/操作` 即可（子目录控制器用 `.` 分隔，如 `/admin/cron.dashboard/index`）。
- **对外 API 与固定前台 URL**：在对应应用的 `tp6/app/{应用名}/route/*.php` 显式声明，必要时搭配 `->completeMatch()` 与兜底规则阻止未预期回退。
- **URL 命名**：全小写、中划线分隔（如 `/api/upload/local-direct`），禁止大写与空格。

## 4. 路由排查顺序

当路由未按预期生效时，按以下顺序定位：

1. **确认命中的应用**：检查 URL 首段是否对应 `tp6/app/` 下的某个目录（含已安装扩展模块）；若是，请求会进入该应用并忽略 `home` 与根目录路由；同时确认该应用不在 `deny_app_list` 中。
2. **确认路由文件位置**：自定义路由是否放在命中应用的 `tp6/app/{应用名}/route/*.php` 顶层（非更深子目录）。
3. **检查路由匹配与 HTTP 方法**：直接核对命中应用的 `route/*.php` 文件中的 HTTP 方法（`GET`/`POST`）、路由路径、参数正则 `pattern` 与 `completeMatch()`，并通过实际 HTTP 请求验证匹配结果（注意：当前版本的 `php think route:list` 默认仅扫描根目录 `tp6/route/`，不能直接用于列出多应用级路由）。
4. **排查控制器解析失败**：确认控制器命名空间、文件名大小写、路由目标（无需重复写应用名前缀）及方法名存在；若仅想响应自定义路由，检查是否因 `url_route_must => false` 回退到了默认控制器分发。
