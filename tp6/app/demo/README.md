### 示例模块

后台常用页面示例，供开发时参考。**仅用于开发环境，生产环境请勿安装。**

默认关闭整个 demo 应用。要在本地使用，请在 tp6/.env 顶部（第一个配置分组之前）同时设置 APP_DEBUG = true 和 DEMO_ENABLED = true。修改后在 tp6/ 执行 `php think clear` 并重启服务。关闭任一开关后，已有演示菜单自动隐藏，再次开启时恢复。内置图标示例复用后台图标选择页；Element 示例保留搜索和复制功能。

```
│ 示例
│
├─ 打开新页面      demo/admin.router/openNewIframe
├─ 页面
│  ├─ 列表页       demo/admin.page/list
│  ├─ 表单页       demo/admin.page/form
│  └─ 图片预览     demo/admin.page/image
├─ Iconfont
│  ├─ 内置Iconfont      demo/admin.iconfont/aliIconFont
│  └─ Element Iconfont  demo/admin.iconfont/elementIconfont
├─ 图片处理
│  ├─ 图片裁剪     demo/admin.image/index
│  └─ 图片裁剪面板 demo/admin.image/cropImage（弹窗页，不在菜单显示）
└─ 上传示例
   ├─ 上传面板示例 demo/admin.upload/demo
   └─ 直传示例     demo/admin.upload/directUploadDemo（演示详情页，不在菜单显示）
```

#### 图片裁剪

裁剪面板通过 `common/upload.upload/getUploadToken` 获取临时上传凭证，再调用 `common/upload.api/upload` 上传，完成后向父页面派发 `ZTBCMS_IMAGE_CROP_FILE` 事件（`event.detail` 包含 `name`、`url`）。

裁剪跨域图片（如 OSS）时，图片域名需配置允许本站的 CORS，否则无法导出裁剪结果。
