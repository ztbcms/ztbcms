# 安装框架

## 1. 环境要求

- **PHP 版本**：`>= 7.4 < 8.4`（推荐 PHP 8.3）
- **数据库依赖**：MySQL 5.6+ / MariaDB（安装建库时需要）
- **依赖管理**：Composer（用于安装 `tp6/vendor` 依赖）

## 2. 快速开始（本地首次运行）

从干净检出的仓库根目录出发，按以下顺序完成依赖安装、环境检测、系统安装与本地启动（ThinkPHP 命令行入口 `think` 位于 `tp6/` 目录下）：

```bash
# 1. 进入框架源码目录并安装依赖
cd tp6
composer install

# 2. 执行安装前环境检测（不修改数据库与配置）
php think ztbcms:install --checkEnv

# 3. 交互式命令行安装（按提示输入数据库与管理员信息）
php think ztbcms:install
```

安装完成后，回到仓库根目录启动本地内置服务：

```bash
cd ..
make serve
# 等价于：php -S 127.0.0.1:8081 -t ./tp6/public/
```

启动后访问 `http://localhost:8081/`（后台登录入口为 `http://localhost:8081/admin/login/index`）。

## 3. 其他安装方式

### 3.1 网页控制台安装

配置 Web 服务运行目录（Document Root）指向 `tp6/public/`（或通过 `make serve` 启动本地服务），在浏览器访问 `http://{您的域名}/install/index/index`，按向导步骤完成安装即可。

### 3.2 命令行静默安装（CI/CD 与自动化部署）

在 `tp6/` 目录下使用 `--force`（或 `-f`）执行无交互静默安装。注意：`-f` 除了跳过交互提问、未传可选参数使用默认值外，还会在环境检测未通过时强制继续执行；若已存在安装标记（`install.lock` 或 `.env` 安装配置），或目标数据库已存在对应前缀的 `user` 表，安装程序将阻止重复安装，重新覆盖安装需另行显式传入 `--overwrite`（会清空同前缀数据表并覆写安装配置，请先备份）。

```bash
cd tp6
php think ztbcms:install -f \
  --db_host 127.0.0.1 \
  --db_port 3306 \
  --db_name your_db \
  --db_user root \
  --db_pwd root_password \
  --manager admin \
  --manager_pwd admin_password
```

> **进阶参考**：关于完整参数说明、防重复安装机制及重装指南，请查阅 [系统安装向导](../../../tp6/app/install/README.md)。

## 4. 生产环境伪静态配置 (URL 重写)

使用 Nginx 或 Apache 部署时，请先将站点根目录（Document Root）指向 `tp6/public/`，再按对应 Web 服务器启用 URL 重写：

### Nginx

在对应站点 `vhost` 配置中添加如下转发规则：

```nginx
location / {
    # ... 省略部分原有配置 ...
    if (!-e $request_filename) {
        rewrite ^(.*)$ /index.php/$1 last;
        break;
    }
}
```

### Apache

仓库已内置现成的重写规则文件 [tp6/public/.htaccess](../../../tp6/public/.htaccess)，无需手工重新创建，只需满足以下启用条件：

1. 站点 `DocumentRoot` 指向 `tp6/public/`。
2. 在 `httpd.conf` 中已加载 `mod_rewrite.so` 模块。
3. 对应目录配置将 `AllowOverride None` 调整为 `AllowOverride All`，使 `tp6/public/.htaccess` 生效。
