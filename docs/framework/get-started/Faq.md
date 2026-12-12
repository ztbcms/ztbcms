
### `url()`使用

```php
# 错误，返回UrlBuild对象
$u = url('/a/b/c'); 
# 正确，返回string
$u = url('/a/b/c')->build();
# ztbcms 改进用法：
$u = build_url('/a/b/c');
```

### 权限

角色层级（`parentid`）决定**可管理的目标范围与授权上限**：父角色可管理其下级子角色，且在拥有角色授权接口权限的前提下，给子角色授权时只能授予父角色自身已拥有的菜单权限子集；普通角色运行时鉴权只核对自身的 `access` 授权记录，不会自动继承父角色或汇总子角色权限；超级管理员（`role_id = 1`）拥有全部权限，无需单独授权。详细规则与父子角色示例请查阅 [菜单与权限 — 父子角色与权限边界](../architecture/Menu.md#父子角色与权限边界)。


### 为什么我的session设置无效？

TP6为了提高性能默认关闭session，需要显式启用 `\think\middleware\SessionInit::class`：
- 全局：在 `tp6/app/middleware.php` 取消注释 `\think\middleware\SessionInit::class`。
- 模块：在对应模块的 `middleware.php`（如 `tp6/app/api/middleware.php`）加入 `\think\middleware\SessionInit::class`。
- 控制器：在控制器 `$middleware` 属性中添加 `\think\middleware\SessionInit::class`，精准到单个控制器。

注意：为了性能，优先按需启用（模块或控制器级），不建议全局常开。
