# 菜单与权限

> 模块的安装、卸载与已安装模块的菜单同步，请统一查阅 [模块开发文档](./ModuleDevelopment.md) 中的 [模块安装流程](./ModuleDevelopment.md#模块安装流程)、[已安装模块菜单同步](./ModuleDevelopment.md#已安装模块菜单同步) 与 [模块卸载流程](./ModuleDevelopment.md#模块卸载流程)（后台安装/卸载接口均为 `POST` 接口，不可通过浏览器直接 GET 访问，推荐使用后台「模块 → 本地模块」页面或 `tp6/` 目录下的 `php think module:*` 命令）。

## 权限说明

管理后台默认对继承 `AdminController` 的控制器执行 RBAC 权限校验，配置方式分为两种：

### 1. 代码免鉴权配置

> 使用场景：由开发人员决定无需分配角色权限即可访问的 Action（如“获取当前登录用户的后台菜单”）。

在控制器中通过 `$noNeedPermission` 指定免校验的 Action：

```php
class Foo extends AdminController
{
    public $noNeedPermission = ['addItem'];
    // public $noNeedPermission = ['*']; // 忽略当前控制器的全部 Action
}
```

### 2. 管理后台角色授权

进入管理后台：**角色管理 → 角色列表 → 权限设置**，为普通角色勾选可访问的菜单与权限节点。

左侧栏菜单展示判定流程（实现见 `MenuModel::getAdminUserMenuTree()` 与 `MenuService::getMenuByRole()`）：

```text
获取全部菜单
  └─ 是否为超级管理员（role_id = 1）？
       ├─ 是 → 保留全部菜单
       └─ 否 → 仅保留当前角色在 access 表中精确匹配的已授权菜单
  ↓
过滤隐藏菜单（status = 0）及未启用的 demo 应用菜单
  ↓
构建并返回侧栏菜单树（最多展示三层）
```

> `$noNeedPermission` 仅影响请求路由鉴权，不会自动赋予普通角色侧栏菜单展示权限。

## 路由权限匹配规则

权限节点路由格式为 `app/controller/action`（子目录控制器使用 `.` 分隔，如 `admin.user.role`）。常见示例：

- `member/admin.Role/settingList`
- `member/Role/settingList`

校验流程按 `app → controller → action` 顺序匹配当前角色的授权记录（具体实现见 `app\common\middleware\AdminAuth` 与 `app\admin\service\RbacService`）。其中 `%` 为通配符，按层级段数匹配：

- `member/admin.Role/%`：匹配 `member/admin.Role` 控制器的所有 Action
- `member/admin.%/%`：匹配 `member` 应用中 `admin` 目录直属控制器（如 `admin.Role`）的所有 Action；对于 `admin.user.Role` 等更深层级的控制器，需使用对应层级的通配符（如 `member/admin.%.%/%`）
- `member/%/%`：匹配 `member` 应用下所有控制器的所有 Action
- `%/%/%`：匹配全部应用的所有控制器与 Action

> **注意**：普通角色的左侧菜单加载（`MenuService::getMenuByRole()`）和可转授权菜单范围均采用精确匹配（`hasExactAccess()`），而请求路由鉴权支持 `%` 通配符；因此通过通配符拥有某路由访问权限，并不必然意味着对应菜单会在侧边栏展示或可被转授权。

## 父子角色与权限边界

后台角色通过 `parentid` 组织为树形层级（实现见 `app\admin\service\RoleService`、`app\admin\service\RbacService` 与 `app\admin\service\AccessService`），权限与层级关系遵循以下规则：

1. **超级管理员（`role_id = 1`）**：固定拥有 `%/%/%` 全部权限，无需在 `access` 表单独授权，可管理所有普通角色。
2. **运行时鉴权不自动继承**：普通角色在请求鉴权与菜单加载时，仅核对 `access` 表中**授予该角色自身**的记录；子角色不会自动继承父角色的权限，父角色也不会自动获得子角色独有的记录。
3. **角色层级决定可管理的目标范围，操作者自身权限决定可授予的菜单范围**：
   - 上级角色仅能管理其下级子角色（编辑、删除、授权），不能管理同级、上级或无上下级关系的角色；
   - 普通父角色需先拥有角色管理/权限设置等接口自身权限（如 `admin/Role/authorize`），在给子角色授权时**只能从父角色自身当前已拥有的菜单权限中勾选授予**（即子角色新获授权必为父角色当前权限的子集），越权勾选会被拦截。

### 父子角色示例

假设角色层级为：**超级管理员（`id=1`） → 运营主管（`id=2, parentid=1`） → 运营专员（`id=3, parentid=2`）**，且运营主管已拥有角色管理与权限设置（`admin/Role/authorize` 等）所需的后台操作权限。以下仅以业务菜单 A、B、C、D 说明授权范围：

- 超级管理员给「运营主管」授予了菜单 **A（列表查看）、B（内容编辑）、C（内容删除）**。
- 「运营主管」可以管理其子角色「运营专员」，但在给「运营专员」授权时：
  - 只能勾选 **A / B / C** 中的子集（例如仅授予 **A、B**），无法授予「运营主管」自身没有的 **D（系统配置）**；
  - 若尚未给「运营专员」单独授权，则「运营专员」没有任何后台菜单权限（不会因为父角色有 A/B/C 而自动生效）；
  - 后续若超级管理员收回了「运营主管」的 **B** 权限，已写入「运营专员」`access` 表的 **B** 不会自动级联撤销，如需收紧权限应同步重新授权「运营专员」。

## 前端菜单按钮权限

在模板中按当前登录管理员的权限控制操作按钮显示：

```php
<?php if (\app\admin\service\AdminUserService::getInstance()->hasPermission('app', 'controller', 'action')) { ?>
    <!-- 你的前端按钮代码 -->
<?php } ?>
```
