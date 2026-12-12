# 4. 前端页面手册（增强版）

## 4.1 适用范围

本文面向后台页面开发，重点覆盖本项目最常见的页面场景：列表、弹窗、表单、上传、权限按钮、页签。

- 页面整体仍以当前项目现有写法为准
- 优先复用已有公共能力，不额外引入新交互体系
- 新页面尽量做到结构统一、交互统一、返回处理统一

## 4.2 页面基础约定

### 页面结构

后台页面推荐统一放在 `#app` 容器内，并使用 `el-card` 包裹主体内容。

```html
<div id="app" v-cloak>
    <el-card>
        页面内容
    </el-card>
</div>
```

推荐约定：

- 页面根节点加 `v-cloak`
- 操作区、筛选区、表格区、分页区分块清晰
- 新增和编辑尽量复用同一份表单页
- 页面加载完成后再拉取首屏数据

## 4.3 列表页标准写法

### 推荐结构

一个完整列表页，通常包含四块：

1. 筛选区
2. 工具按钮区
3. 表格区
4. 分页区

最小结构示例：

```html
<el-row :gutter="10" style="margin-bottom: 15px;">
    <el-col :span="24">
        <el-button type="primary" size="small" @click="handleAdd">新增</el-button>
        <el-button size="small" @click="getList">刷新</el-button>
    </el-col>
</el-row>

<el-table :data="list" highlight-current-row style="width: 100%;">
    <el-table-column label="名称" prop="name"></el-table-column>
    <el-table-column label="操作" width="180">
        <template slot-scope="{row}">
            <el-button type="text" size="mini" @click="handleEdit(row.id)">编辑</el-button>
            <el-button type="text" size="mini" @click="handleDelete(row.id)">删除</el-button>
        </template>
    </el-table-column>
</el-table>
```

### 列表页建议

- 查询条件命名统一，和后端字段保持一致
- 刷新列表统一走 `getList()`
- 删除、启停、批量处理等操作成功后，统一刷新列表
- 树形列表、懒加载列表，优先参考现有地区管理页写法

## 4.4 弹窗场景

### 什么时候用弹窗

优先用弹窗的场景：

- 新增/编辑字段较少
- 只需要做一次短操作
- 操作完成后需要回到原列表继续处理

推荐用法：

```js
layer.open({
    type: 2,
    title: '编辑数据',
    content: url,
    area: ['700px', '550px'],
    end: function () {
        that.getList();
    }
});
```

### 什么时候不要用弹窗

以下场景更适合新页签：

- 表单很长
- 需要多块内容协同编辑
- 需要频繁切换详情、日志、配置子页

## 4.5 表单场景

### 推荐结构

表单页统一使用 `el-form`、`rules`、`submitForm` 这套结构。

```html
<el-form ref="elForm" :model="formData" :rules="rules" label-width="120px">
    <el-form-item label="名称" prop="name">
        <el-input v-model="formData.name" placeholder="请输入名称"></el-input>
    </el-form-item>
    <el-form-item>
        <el-button type="primary" @click="submitForm">保存</el-button>
        <el-button @click="closeWindow">取消</el-button>
    </el-form-item>
</el-form>
```

```js
submitForm: function () {
    var that = this;
    that.$refs.elForm.validate(function (valid) {
        if (!valid) return;

        that.httpPost(url, that.formData, function (res) {
            if (res.status) {
                that.$message.success(res.msg || '保存成功');
            } else {
                that.$message.error(res.msg || '保存失败');
            }
        });
    });
}
```

### 表单建议

- 新增和编辑尽量共用一份页面
- 编辑时先拉详情，再回填数据
- 规则写在 `rules`，不要把所有提示都塞进提交时判断
- 保存成功后，要么关闭弹窗并刷新父页面，要么跳回列表，不要停在半完成状态

## 4.6 上传场景

后台页面优先复用内置的统一上传面板（支持图片、视频、文件及图库分组），通过 `layer.open` 打开面板并监听对应的 `window` 回调事件回填表单：

```js
// 在 Vue 实例中监听上传面板回调（图片为 ZTBCMS_UPLOAD_IMAGE，视频/文件分别为 ZTBCMS_UPLOAD_VIDEO / ZTBCMS_UPLOAD_FILE）
mounted: function () {
    this.handleUploadImage = (event) => {
        var files = (event.detail && event.detail.files) || [];
        if (files.length > 0) {
            this.formData.cover = files[0].fileurl;
        }
    };
    window.addEventListener('ZTBCMS_UPLOAD_IMAGE', this.handleUploadImage);
},
beforeDestroy: function () {
    window.removeEventListener('ZTBCMS_UPLOAD_IMAGE', this.handleUploadImage);
},
methods: {
    // 通过独立方法打开统一上传面板，避免重复注册监听器
    openUploadPanel: function () {
        layer.open({
            type: 2,
            title: '选择图片',
            content: "{:api_url('common/upload.panel/index')}?module=image&max_select=1",
            area: ['720px', '550px']
        });
    }
}
```

页面层接入注意事项：

- 仅需在表单内直接上传时，可使用 Element UI 的 `el-upload`；上传至同源后台接口时需传入 `:headers="csrfHeaders"`（参见 [后端开发手册 — 后台 CSRF 校验](../dev-guides/backend.md#后台-csrf-校验)），并在 `on-success` 回调中把返回的访问地址（`fileurl`）回填到表单或列表。
- 上传面板可选参数、API 接口协议、返回字段、直传流程及旧客户端迁移映射，请统一查阅 [上传组件使用教程](../components/UPLOAD_GUIDE.md)。

## 4.7 权限按钮

### 基本原则

- 有权限才显示按钮
- 没权限时优先直接不显示，而不是显示后点了再报错
- 页面按钮权限应与后端接口权限保持一致

现有页面常见写法：

```php
<?php if (\app\admin\service\AdminUserService::getInstance()->hasPermission('common', 'cron.dashboard', 'addOrEditCron')){ ?>
    <el-button @click="createCron" type="primary" size="mini">新增任务</el-button>
<?php } ?>
```

使用建议：

- 列表顶部按钮做一次权限判断
- 行内操作按钮也要单独判断
- 删除、导出、审核这类高风险操作不要漏权限控制

## 4.8 页签与页面切换

后台页签分为两类：**框架级多页面页签（iframe）**与**页面内分类页签（`el-tabs`）**。

### 1. 打开与刷新后台新页签

在后台主框架内打开新页签，统一调用 `Ztbcms.openNewIframeByUrl('标题', url)`（引入 `vue-common.js` 后也可直接调用 `this.openNewIframeByUrl('标题', url)`）；当页面脱离后台框架独立访问时，该方法会自动降级为当前窗口跳转：

```js
openTaskLog: function () {
    Ztbcms.openNewIframeByUrl('任务日志', "{:api_url('/common/cron.dashboard/cronLog')}");
}
```

刷新页面与回刷父页推荐做法：

| 场景 | 实际调用 / 操作 | 说明 |
| --- | --- | --- |
| 主框架刷新指定页签 | 顶部页签栏右键「刷新」（触发主框架 Vue 实例的 `refreshTag(tempIndex)`） | `refreshTag` 属于 `dashboard/index.php` 主框架实例方法，子页面不直接调用 |
| 子页面整页刷新 | `window.location.reload()` | 重新加载当前 iframe 页面 |
| 子页面局部刷新数据 | `this.getList()` | 仅重拉列表数据；弹窗操作后可在 `layer.open` 的 `end` 回调触发父页 `that.getList()` |

- 不再使用已废弃的 `Ztbcms.openNewIframeByRouter` 或手派底层 `adminOpenNewFrame` 事件。

### 2. 页内分类页签（`el-tabs`）

同一页面需要按分类、状态或资源类型切换视图时，使用 `el-tabs`：

```html
<el-tabs v-model="activeTab" @tab-click="handleTabChange">
    <el-tab-pane :label="'Redis 链接（' + total + '）'" name="1"></el-tab-pane>
</el-tabs>
```

使用建议：

- 新增、编辑、日志、详情等独立页面优先开新页签，短表单与轻量操作优先弹窗；
- 页内切换 `el-tabs` 时重新拉取当前页签数据，避免把互不相关的功能硬塞进同一组页签。

## 4.9 常见页面组合

### 列表 + 弹窗编辑

适用于轻量增删改，操作完成后回到原列表继续处理。

### 列表 + 新页签详情

适用于详情内容较多、需要继续向下操作的页面。

### 详情 + 子页签

适用于一个对象下挂多类信息，例如基础信息、日志、附件、配置。

选择原则：

- 内容短、动作短，用弹窗
- 内容长、结构复杂，用新页签
- 同一个对象下多块内容切换，用页签

## 4.10 图标配置

图标配置仍沿用现有做法：

1. 到 `iconfont.cn` 选取图标
2. 在对应后台页面引入图标脚本
3. 在菜单或页面中设置图标

补充说明：

- ztbcms 默认后台图标已内置，可查看 `/statics/admin/ztbcms/iconfont/demo_index.html`
- 替换 icon 后，请同步检查 `/admin/Iconfont/index` 页面内容

## 4.11 开发检查清单

页面完成前，至少逐项检查：

- 首屏是否能正常打开
- 列表是否能正确加载、刷新、分页
- 弹窗是否能打开、关闭、回刷父页面
- 表单是否能校验、提交、回显
- 上传是否能成功并正确回填
- 权限按钮是否符合当前账号权限
- 新页签打开是否正常
- 页签切换后数据是否正确刷新
- 成功、失败、空数据三类场景是否都验证过
