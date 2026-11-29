## ZTBCMS

基于ThinkPHP 6 + ElementUI的快速开发框架

相关文档：[ThinkPHP文档](https://www.kancloud.cn/manual/thinkphp6_0/) | [ThinkTemplate模板](https://www.kancloud.cn/manual/think-template) | [PHP之道](http://www.phptherightway.com)

## 主要特性

- 完善的后台管理系统
    - 基于角色的权限管理
    - 计划任务、消息、上传、队列、Redis...
- 完善的前端功能
    - 后台的默认框架 [ElementUI](https://element.eleme.cn/)
    - 强大的弹出层组件 [Layer](https://layer.layui.com/)
- 扩展性强，支持安装卸载模块

## 设计理念

- 延续 ThinkPHP『大道至简』的设计
- 约定大于配置，上手即用
- 页面即使用手册，尽量减少文档的编写

## 环境要求

* PHP版本 >= 7.4 < 8.4（推荐 PHP 8.3）
* MySQL 5.6+。MySQL 5.6 需启用 InnoDB 的 `innodb_file_per_table=ON`、`innodb_file_format=Barracuda` 和 `innodb_large_prefix=ON`，以支持安装表结构中的 `utf8mb4` 长索引。
* Apache 2.4 、Nginx 1.18
* 可选的配置URL重写，参考[ThinkPHP - URL重写](http://document.thinkphp.cn/manual_3_2.html#url_rewrite)
* 建议使用[宝塔](https://www.bt.cn/?invite_code=MV9xcml5enc=)来部署

## 下载安装

下载最新**稳定版**
```shell
$ git clone --branch master https://github.com/ztbcms/ztbcms.git
```

下载最新**开发版**(慎用)
```shell
$ git clone --branch develop https://github.com/ztbcms/ztbcms.git
```

## 运行性能

本地使用 `make serve` 启动。PHP 已加载 OPcache 或扩展位于 PHP 扩展目录时，启动命令会启用 OPcache，并以 1 秒为间隔检查源码更新。

生产环境请在处理 HTTP 请求的 PHP 配置中加载 OPcache 并设置 `opcache.enable=1`。如果使用 PHP-FPM，请重新加载 PHP-FPM 使配置生效。将 `tp6/.env` 中的 `APP_DEBUG` 设为 `false`，即可关闭调试跟踪并启用数据库字段缓存。

## License

[Apache License](LICENSE)

