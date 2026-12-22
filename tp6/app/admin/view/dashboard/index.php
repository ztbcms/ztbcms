<link href=/statics/admin/pages/dashboard/static/css/reset.css rel=stylesheet>

<div id="app" v-cloak>
    <!-- 导航 -->
    <div class="sidebar-container" ref="nav">
        <el-row class="tac">
            <el-col class="scroll-Y">
                <!-- 左侧菜单  -->
                <el-menu
                        default-active="2"
                        class="el-menu-vertical-demo"
                        text-color="rgb(191, 203, 217)"
                        active-text-color="#409eff"
                        :collapse="isnavHid"
                        :default-active="tagData.defaultActive"
                        :class="{hid : minHid}"
                        :unique-opened="true"
                >
                    <div v-for="(item, index) in navData" :key="item.id">
                        <el-menu-item v-if="item.items.length === 0" :index="item.id" @click="goUrl([item.name], item)">
                            <i style="vertical-align:unset;" class="iconfont" :class="[item.icon]"></i>
                            <span slot="title">{{item.name}}</span>
                        </el-menu-item>
                        <el-submenu v-else :index="item.id">
                            <template slot="title">
                                <i style="vertical-align:unset;" class="iconfont" :class="[item.icon]"></i>
                                <span class="title">{{item.name}}</span>
                            </template>
                            <div v-for="(val, j) in item.items" :key="val.id">
                                <el-menu-item v-if="val.items.length === 0" :index="val.id"
                                              @click="goUrl([item.name, val.name], val)">
                                    <template slot="title">
                                        <span class="title">{{val.name}}</span>
                                    </template>
                                </el-menu-item>
                                <el-submenu :index="val.id" v-else>
                                    <template slot="title">
                                        <span class="title">{{val.name}}</span>
                                    </template>
                                    <el-menu-item v-for="(sub, v) in val.items" :key="sub.id" :index="sub.id"
                                                  @click="goUrl([item.name, val.name, sub.name], sub)">
                                        <template slot="title">
                                            <span class="title">{{sub.name}}</span>
                                        </template>
                                    </el-menu-item>
                                </el-submenu>
                            </div>
                        </el-submenu>
                    </div>
                </el-menu>
            </el-col>
        </el-row>
    </div>
    <!-- 内容 -->
    <div class="centent" :class="{hid : !isnavHid}">
        <div class="navbar">
            <div class="left">
                <div class="nav">
                    <i class="el-icon-s-fold navicon" @click="navShow()" :class="{navShow : isnavHid}"></i>
                    <el-breadcrumb separator="/">
                        <el-breadcrumb-item v-for="(item, index) in tagData.breadcrumb" :key="index">{{item}}
                        </el-breadcrumb-item>
                    </el-breadcrumb>
                </div>

                <div class="nav_right">
                    <!--  消息列表 -->
                    <el-popover
                            class="message-list"
                            placement="bottom"
                            width="300"
                            trigger="hover"
                            v-model="showMsg"
                    >
                        <div style="padding-bottom: 8px;border-bottom: 1px solid gainsboro;">
                            <span>实时拉取通知</span>
                            <el-switch v-model="loopPullMsg"
                                       @change="onLoopPullMsgChange">
                            </el-switch>
                        </div>
                        <div v-for="item in msgList" @click="readMsg(item.id)">
                            <div class="message-item">
                                <i class="el-icon-s-opportunity" style="color: red;" v-if="item.read_status == 0"></i>
                                <span>{{item.content | ellipsis}}</span>
                            </div>
                        </div>
                        <div style="text-align: center; padding-top: 8px;" @click="toShowMsg">
                            <a style="color:#000;" href="javascript:void(0)">查看所有通知 >></a>
                        </div>
                        <div slot="reference" style="display: inline-block;margin-right: 20px;">
                            <span style="position: relative">
                                <i class="el-icon-bell" style="font-size: 22px;"></i>
                            </span>
                            <span v-if="msgList.length > 0"
                                  style="width: 6px;height: 6px;border-radius: 10px;background-color: #F56C6C;position: absolute;"></span>
                        </div>
                    </el-popover>

                    <!--  操作下拉框 -->
                    <el-dropdown>
                        <span class="el-dropdown-link">
                            <template v-if="adminUserInfo && adminUserInfo.name">
                            {{ adminUserInfo.name }}（{{ adminUserInfo.role_name }}）<i
                                        class="el-icon-arrow-down el-icon--right"></i>
                            </template>
                        </span>
                        <el-dropdown-menu slot="dropdown">
                            <el-dropdown-item v-if="hasPermission_cleanCache">
                                <span @click="click_cleancache">清理缓存</span>
                            </el-dropdown-item>
                            <el-dropdown-item>
                            <span @click="click_logout">
                                注销
                            </span>
                            </el-dropdown-item>
                        </el-dropdown-menu>
                    </el-dropdown>
                </div>

            </div>
            <div class="tag" ref="tagScroll">
                <div class="list" ref="tagList">
                    <div
                            class="tag-item"
                            :class="{show : item.url === iframeUrl}"
                            v-for="(item, index) in tags"
                            :key="index"
                            :ref="'tag-' + index"
                            @click="clickTag(index)"
                            @contextmenu.prevent="openContextMenu($event, item, index)"
                    >
                        <div class="chebox"></div>
                        {{item.name}}
                        <i class="el-icon-close" @click.stop="closeTag(index)"></i>
                    </div>
                </div>
            </div>
            <ul class="contextmenu" ref="contextmenu">
                <li @click="refreshTag(tempIndex)">刷新</li>
                <li @click="closeTag(tempIndex)">关闭本页</li>
                <li @click="closeOtherTag(tempIndex)">关闭其他</li>
                <li @click="closeAllTag">关闭所有</li>
            </ul>
        </div>
        <section class="app-main">
            <template v-for="(url, index) in iframeUrls">
                <iframe :id="'iframe-'+index" :src="url" :key="url" frameborder="0" class="iframe"
                        :style="{display: iframeUrl == url ? 'block': 'none'}"></iframe>
            </template>
        </section>
    </div>
    <div class="mask" v-show="!minHid" @click="maskClick"></div>
</div>

<style>
    [v-cloak] {
        display: none;
    }

    #app {
        /* display: flex; */
    }

    .sidebar-container {
        transition: .23s;
        width: max-content;
        height: 100%;
        position: fixed;
        font-size: 0;
        top: 0;
        bottom: 0;
        left: 0px;
        overflow: hidden;
        background: rgb(48, 65, 86);
        z-index: 11;
    }

    .sidebar-container .tac {
        position: relative;
        height: 100%;
        z-index: 2;
    }

    .sidebar-container .el-col {
        height: 100%;
    }

    .scroll-Y {
        overflow-y: auto;
        overflow-x: hidden;
    }

    .scroll-Y::-webkit-scrollbar {
        display: none
    }

    .sidebar-container .el-menu {
        border-right: 0;
        background: inherit;
    }

    .el-menu-vertical-demo:not(.el-menu--collapse) {
        width: 180px;
        min-height: 400px;
    }

    .sidebar-container .el-menu-item:hover,
    .sidebar-container .el-submenu__title:hover,
    .el-menu-item:hover {
        background-color: #001528 !important;
    }

    .centent {
        position: relative;
        height: 100%;
        margin-left: 36px;
        flex: 1;
        transition: .23s ease-in;
        z-index: 10;
    }

    .centent .navicon {
        transition: .23s;
        transform: rotate(0deg);
        cursor: pointer;
    }

    .centent .navShow {
        transform: rotate(-90deg);
    }

    .centent .el-breadcrumb__inner {
        color: #333 !important;
    }

    .centent .el-breadcrumb__item:last-of-type .el-breadcrumb__inner {
        color: #97a8be !important;
    }

    .el-badge__content {
        background-color: #F56C6C;
        border-radius: 10px;
        color: #FFF;
        display: inline-block;
        font-size: 6px;
        height: 14px;
        line-height: 14px;
        padding: 0 5px;
        text-align: center;
        white-space: nowrap;
        border: 1px solid #FFF;
    }

    .el-submenu .el-menu--inline {
        background-color: #1f2d3d;
    }

    .el-submenu {
        transition: .23s;
    }

    .el-menu-item:focus {
        background-color: initial;
    }

    .el-submenu__title {
        overflow: hidden;
    }

    .el-submenu__title .title {
        color: rgb(191, 203, 217);
    }

    .el-menu--collapse {
        width: 36px;
    }

    .el-menu--collapse.hid {
        width: 0px;
    }

    .el-menu--collapse .el-submenu__title > span,
    .el-menu--collapse .el-submenu__title .el-icon-arrow-right {
        height: 0;
        width: 0;
        overflow: hidden;
        visibility: hidden;
        display: inline-block;
    }

    .el-menu--collapse .el-menu-item {
        padding: 0 !important;
    }

    .el-menu--collapse .el-submenu__title,
    .el-menu--collapse .el-tooltip {
        padding-left: 10px !important;
    }

    .el-menu--collapse .el-submenu__title:hover {
        background-color: rgb(38, 52, 69) !important;
    }

    .el-menu--popup-right-start {
        background-color: #304156;
    }

    .el-submenu__title:focus,
    .el-submenu__title:hover {
        background-color: #001528 !important;
    }

    .navbar {
        width: 100%;
        height: 85px;
        border-bottom: 1px solid #d8dce5;
        background: #fff;
    }

    .navbar .left {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin: 0 10px;
    }

    .iconfont {
        font-size: 16px;
        margin-right: 4px;
    }

    .navbar .left .nav {
        display: flex;
        align-items: center;
        height: 50px;
    }

    .navbar .tag {
        margin-left: 10px;
        overflow-x: auto;
    }

    .navbar .list {
        display: flex;
        width: max-content;
    }

    .navbar .tag::-webkit-scrollbar {
        height: 4px;
    }

    .navbar .tag::-webkit-scrollbar-thumb {
        border-radius: 10px;
        background-color: rgba(0, 0, 0, 0);
        transition: 1s;
    }

    .navbar .tag:hover::-webkit-scrollbar-thumb {
        background-color: rgba(0, 0, 0, .2);
    }

    .navbar .tag .el-tag {
        cursor: pointer;
        margin-right: 10px;
    }

    .navbar .el-icon-s-fold {
        font-size: 26px;
        margin-right: 10px;
    }

    .navbar .right {
        margin: 10px 20px 0;
        cursor: pointer;
    }

    .navbar .nav_right {
        display: flex;
        align-items: center;
        height: 50px;
    }

    .app-main {
        height: calc(100% - 86px);
        background: #fff;
    }

    .iframe {
        width: 100%;
        height: 100%;
    }

    .sidebar-container.hid {
        width: 0px;
        /* left: -180px; */
    }

    .mask {
        position: fixed;
        background-color: rgba(0, 0, 0, .2);
        width: 100%;
        height: 100%;
        top: 0;
        left: 0;
    }

    .centent.hid {
        margin-left: 180px;
    }

    .tag-item {
        display: inline-flex;
        position: relative;
        cursor: pointer;
        height: 26px;
        border: 1px solid #d8dce5;
        color: #495060;
        background: #fff;
        padding: 0 8px;
        font-size: 12px;
        margin-left: 5px;
        margin-top: 4px;
        border-radius: 4px;
        align-items: center;
    }

    .tag-item.show {
        background-color: #2196f3;
        color: #fff;
        border-color: #2196f3;
    }

    .tag-item.show .chebox {
        display: inline-block;
    }

    .tag-item .chebox {
        display: none;
        width: 8px;
        height: 8px;
        background: #fff;
        border-radius: 50%;
        margin-right: 8px;
    }

    .tag-item .el-icon-close {
        width: 15px;
        height: 15px;
        text-align: center;
        line-height: 15px;
        font-size: 12px;
        border-radius: 50%;
        margin-left: 8px;
        transition: .3s;
    }

    .tag-item .el-icon-close:hover {
        background-color: #b4bccc;
        color: #fff;
    }

    .contextmenu {
        display: none;
        margin: 0;
        background: #fff;
        z-index: 100;
        position: absolute;
        list-style-type: none;
        padding: 5px 0;
        border-radius: 4px;
        font-size: 12px;
        font-weight: 400;
        color: #333;
        -webkit-box-shadow: 2px 2px 3px 0 rgba(0, 0, 0, .3);
        box-shadow: 2px 2px 3px 0 rgba(0, 0, 0, .3);
    }

    .contextmenu li {
        margin: 0;
        padding: 7px 16px;
        cursor: pointer;
        min-width: 80px;
    }

    .contextmenu li:hover {
        background: #eee;
    }

    @media screen and (max-width: 1024px) {
        .centent {
            margin-left: 0 !important;
            display: block;
        }

        .mask {
            z-index: 10 !important;
        }
    }

    @media screen and (max-width: 1200px) {
        .centent {
            margin-left: 36px;
        }

        .sidebar-container {
            left: 0;
        }

        .mask {
            z-index: -10;
        }
    }

    /*顶栏消息部分*/
    .el-dropdown-link {
        cursor: pointer;
    }

    .message-list {
        margin-right: 4px;
    }

    .message-item:first-child {
        padding-top: 12px;
    }

    .message-item {
        padding-top: 4px;
        padding-bottom: 4px;
    }

    .message-item:hover {
        color: #66b1ff;

    }

    /*顶栏消息部分 END*/
</style>

<script>
    var app = new Vue({
        el: '#app',
        data: {
            isnavHid: false,
            minHid: false,
            windowSize: 1920,
            // 左侧菜单
            navData: [],
            // 当前iframe内容页
            iframeUrl: '',
            iframeUrls: [],
            // 标签列表
            tags: [
                // {name: '概括', url: 'http://ztbweb.cn', breadcrumb: ['概括'], defaultActive: '1Admin'}
            ],
            // 单线右键选中项
            temData: {},
            // 单线右键选中项序号
            tempIndex: -1,
            //用户等级
            adminUserInfo: {
                role_name: '',
                name: '',
            },
            // 角色权限列表
            roleAccessList: [],
            // 信息列表
            msgList: [],
            showMsg: false,
            loopPullMsg: false,
        },
        filters: {
            ellipsis: function (value) {
                if (!value) return "";
                if (value.length > 70) {
                    return value.slice(0, 70) + "...";
                }
                return value;
            }
        },
        methods: {
            // url点击事件
            goUrl: function (breadcrumb, data) {
                var that = this
                this.iframeUrl = data.url
                // 判断tags里面是否包含了当前点击的url
                var tagIndex = this.tags.findIndex(function (item) {
                    return item.url === data.url
                })
                if (tagIndex === -1) {
                    // 把点击的导航添加到tag
                    this.iframeUrls.push(data.url)
                    this.tags.push({
                        name: data.name,
                        url: data.url,
                        breadcrumb: breadcrumb,
                        defaultActive: data.id
                    })
                    setTimeout(function () {
                        var tagList = that.$refs.tagList
                        that.setTagScroll(tagList.clientWidth)
                    }, 100)
                    // 判断是否来自小屏的点击
                    if (this.windowSize <= 1024) {
                        this.minHid = true
                        this.isnavHid = true
                    }
                } else {
                    // 获取tag当前位置的offsetLeft值，并且赋值到导航条上
                    var tag = this.$refs['tag-' + tagIndex]
                    if (tag) {
                        tag = tag[0]
                        var container = this.$refs.tagScroll
                        container.scrollTo(tag.offsetLeft - 10, 0)
                    }
                }
            },
            // 点击tag
            clickTag: function (index) {
                var tag = this.tags[index]
                if (tag) {
                    this.iframeUrl = tag.url
                } else {
                    this.iframeUrl = ''
                }
            },
            // tag删除事件
            closeTag: function (index) {
                var tag = this.tags[index]
                this.tags.splice(index, 1)
                this.iframeUrls.splice(index, 1)
                // 判断当前显示的页面是不是要被删除的页面
                if (this.iframeUrl === tag.url) {
                    // tag定位到前一个
                    if (index > 0) {
                        this.clickTag(index - 1)
                    } else {
                        this.iframeUrl = ''
                    }
                    var tagList = this.$refs.tagList
                    this.setTagScroll(tagList.clientWidth)
                }
            },
            setTagScroll: function (x) {
                var container = this.$refs.tagScroll
                container.scrollTo(x, 0)
            },
            // 弹出左侧导航icon,小屏和大屏区分操作
            navShow: function () {
                this.isnavHid = !this.isnavHid
                if (this.windowSize <= 960) {
                    this.minHid = !this.minHid
                }
            },
            // 点击左侧菜单弹出时的浮层，关闭左侧菜单
            maskClick: function () {
                this.minHid = !this.minHid
                this.isnavHid = !this.isnavHid
            },
            // 判断当前浏览器的大小做左边导航的适配
            onresize: function () {
                var clientWidth = document.documentElement.clientWidth
                if (clientWidth <= 960) {
                    this.minHid = true
                    this.isnavHid = true
                    this.windowSize = 960
                } else if (clientWidth <= 1200) {
                    this.minHid = false
                    this.isnavHid = true
                    this.windowSize = 1200
                } else {
                    this.isnavHid = false
                    // this.minHid = false
                    this.windowSize = 1920
                }
            },
            // 右键弹出菜单
            openContextMenu: function (e, data, index) {
                this.temData = data
                this.tempIndex = index
                var navWidth = this.$refs.nav.offsetWidth
                var pageX = e.pageX - navWidth
                var pageY = e.pageY
                this.$refs.contextmenu.style.display = 'block'
                this.$refs.contextmenu.style.left = pageX + 'px'
                this.$refs.contextmenu.style.top = pageY + 'px'
            },
            // 刷新
            refreshTag: function (index) {
                index = index || 0
                if (index >= 0) {
                    var iframeUrl = this.iframeUrls[index]
                    document.getElementById('iframe-' + index).contentWindow.location.href = iframeUrl
                }
            },
            // 关闭其他
            closeOtherTag: function (index) {
                var that = this
                if (this.iframeUrl !== this.tags[index].url) {
                    this.iframeUrl = this.tags[index].url
                }
                this.tags = [this.tags[index]]
                this.iframeUrls = [this.iframeUrls[index]]
            },
            // 关闭全部
            closeAllTag: function () {
                this.iframeUrl = ''
                this.tags = []
                this.iframeUrls = []
            },
            // 初始化
            init: function () {
                var that = this
                window.onresize = function () {
                    that.onresize()
                }
                // 关闭tag上下文菜单
                document.onclick = function () {
                    that.$refs.contextmenu.style.display = 'none'
                }
                // tag的滚动事件
                var container = this.$refs.tagScroll
                var isFF = /FireFox/i.test(navigator.userAgent)
                if (!isFF) {
                    container.addEventListener("mousewheel", function (e) {
                        var v = -e.wheelDelta / 2
                        container.scrollLeft += v
                        e.preventDefault()
                    }, false)
                } else {
                    container.addEventListener("DOMMouseScroll", function (e) {
                        container.scrollLeft += e.detail * 80
                        e.preventDefault()
                    }, false)
                }
            },
            // 获取菜单
            getMenuList: function () {
                var that = this
                var PermissionInLoading = this.$loading({
                    lock: true,
                    text: ''
                });
                $.ajax({
                    url: "{:api_url('/admin/AdminApi/getPermissionInfo')}",
                    method: 'get',
                    params: {}
                }).then(function (res) {
                    PermissionInLoading.close()
                    if (res.status) {
                        that.roleAccessList = res.data.roleAccessList
                        var _menuList = res.data.menuList
                        for (var i = 0; i < _menuList.length; i++) {
                            // 默认icon，仅允许合法图标类名，避免异常类名污染样式
                            var rawIcon = typeof _menuList[i]['icon'] === 'string' ? _menuList[i]['icon'].trim() : ''
                            _menuList[i]['icon'] = /^[A-Za-z0-9_-]{1,100}$/.test(rawIcon) ? rawIcon : 'icon-dashboard'
                        }
                        that.navData = _menuList
                        if (_menuList && _menuList[0]) {
                            var menu1 = _menuList[0]
                            var menu1Items = menu1['items'] || []
                            if (menu1Items.length === 0) {
                                that.goUrl([menu1['name']], menu1)
                            } else {
                                var menu2 = menu1Items[0]
                                var menu2Items = menu2['items'] || []
                                if (menu2Items.length === 0) {
                                    that.goUrl([menu1['name'], menu2['name']], menu2)
                                } else {
                                    var menu3 = menu2Items[0]
                                    var menu3Items = menu3 && menu3['items'] ? menu3['items'] : []
                                    if (menu3 && menu3Items.length === 0) {
                                        that.goUrl([menu1['name'], menu2['name'], menu3['name']], menu3)
                                    }
                                }
                            }
                        }
                    } else {
                        layer.msg(res.msg)
                    }
                })
            },
            //注册事件
            registerEvent: function () {
                this._boundAdminOpenNewFrame = this.handleEvent_adminOpenNewFrame.bind(this)
                window.addEventListener('adminOpenNewFrame', this._boundAdminOpenNewFrame)
                window.__adminOpenNewFrame = function (config) {
                    var title = config.title || ''
                    var url = config.url || ''
                    var event = new CustomEvent('adminOpenNewFrame', {
                        detail: {
                            title: title,
                            url: url
                        }
                    })
                    window.parent.dispatchEvent(event)
                }
            },
            unregisterEvent: function () {
                window.__adminOpenNewFrame = null
                if (this._boundAdminOpenNewFrame) {
                    window.removeEventListener('adminOpenNewFrame', this._boundAdminOpenNewFrame)
                    this._boundAdminOpenNewFrame = null
                }
                if (this._msgInitTimer) {
                    clearTimeout(this._msgInitTimer)
                    this._msgInitTimer = null
                }
                if (this._msgPollTimer) {
                    clearInterval(this._msgPollTimer)
                    this._msgPollTimer = null
                }
            },
            // 获取管理员信息
            getAdminUserInfo: function () {
                var that = this
                $.ajax({
                    url: "{:api_url('/admin/AdminApi/getAdminUserInfo')}",
                    method: 'get',
                    params: {}
                }).then(function (res) {
                    if (res.status) {
                        that.adminUserInfo.name = res.data.username
                        that.adminUserInfo.role_name = res.data.role_name
                    } else {
                        layer.msg(res.msg)
                    }
                })
            },
            /**
             * 打开新窗口
             * @param title 标题
             * @param url 对应的URL
             */
            openNewFrame: function (title, url) {
                this.goUrl([title], {
                    name: title,
                    url: url,
                })
            },
            // 打开新窗口
            handleEvent_adminOpenNewFrame: function (event) {
                this.openNewFrame(event.detail.title, event.detail.url)
            },
            /**
             * 检测是否存在权限
             * @param access_router 访问的路由，格式必须是：/module/controller/action   (与后台的权限配置时一致的)
             * @returns {boolean}
             */
            hasRolePermission: function (access_router) {
                var roleAccessList = this.roleAccessList
                var access_router_arr = access_router.split('/')

                if (access_router_arr.length < 4) {
                    return false
                }
                var module = String(access_router_arr[1] || '').toLowerCase()
                var controller = String(access_router_arr[2] || '').toLowerCase()
                var action = String(access_router_arr[3] || '').toLowerCase()

                // 检测 module 是否有权限
                for (var i = 0; i < roleAccessList.length; i++) {
                    var ruleApp = String(roleAccessList[i].app || '').toLowerCase()
                    var ruleController = String(roleAccessList[i].controller || '').toLowerCase()
                    var ruleAction = String(roleAccessList[i].action || '').toLowerCase()

                    if (ruleApp === '%') {
                        return true
                    }
                    if (ruleApp === module) {
                        // 检测 controller 是否有权限
                        if (ruleController === '%') {
                            return true
                        }
                        if (ruleController === controller) {
                            // 检测 action 是否有权限
                            if (ruleAction === '%') {
                                return true
                            }
                            if (ruleAction === action) {
                                return true
                            }
                        }
                    }
                }

                return false
            },
            // 点击清理缓存
            click_cleancache: function () {
                this.openNewFrame('缓存更新', "{:api_url('/admin/cache/cache')}")
            },
            // 点击退出
            click_logout: function () {
                var that = this
                $.ajax({
                    url: "{:api_url('/admin/Login/doLogout')}",
                    method: 'post',
                    data: {}
                }).then(function (res) {
                    if (res.status) {
                        layer.msg(res.msg)
                        setTimeout(function () {
                            window.location.replace(res.data.redirect)
                        }, 700)
                    } else {
                        layer.msg(res.msg)
                    }
                })
            },
            // 获取后台未读消息
            getAdminMessage: function () {
                var that = this
                $.ajax({
                    url: "{:api_url('/admin/AdminMessage/getAdminMsgList')}",
                    method: 'get',
                    global: false,
                    data: {
                        page: 1,
                        limit: 10,
                        read_status: 0
                    }
                }).then(function (res) {
                    if (res.status) {
                        that.msgList = res.data.items
                        that.showMsg = that.msgList.length > 0
                    }
                })
            },
            // 已读信息
            readMsg: function (id) {
                var that = this;
                $.ajax({
                    url: "{:api_url('/admin/AdminMessage/readMsg')}",
                    method: 'post',
                    data: {
                        ids: [id]
                    }
                }).then(function (res) {
                    if (res.status) {
                        that.getAdminMessage()
                    }
                })
            },
            // 跳转到消息列表
            toShowMsg: function () {
                this.openNewFrame('所有消息', "{:api_url('/admin/AdminMessage/index')}");
                this.showMsg = false
            },
            // 长轮训消息设置变动
            onLoopPullMsgChange: function () {
                localStorage.setItem('__ADMIN_LOOP_PULL_MSG', this.loopPullMsg ? '1' : '0')
            },
        },
        computed: {
            tagData: function () {
                var that = this
                var data = this.tags.find(function (item) {
                    return item.url === that.iframeUrl
                }) || {}
                return {
                    breadcrumb: data.breadcrumb,
                    defaultActive: data.defaultActive
                }
            },
            // 是否有清理缓存权限
            hasPermission_cleanCache: function () {
                return this.hasRolePermission('/admin/Cache/cache')
            }
        },
        created: function () {
            this.onresize()
        },
        mounted: function () {
            var that = this
            this.init()
            this.registerEvent()
            this.getMenuList()
            this.getAdminUserInfo()

            this._msgInitTimer = setTimeout(function () {
                // 拉取最新通知
                that.getAdminMessage()
                // 轮询消息
                that.loopPullMsg = localStorage.getItem('__ADMIN_LOOP_PULL_MSG') === '1'
                that._msgPollTimer = setInterval(function () {
                    if (that.loopPullMsg) {
                        that.getAdminMessage()
                    }
                }, 15 * 1000)
            }, 2 * 1000)
        },
        beforeDestroy: function () {
            this.unregisterEvent()
        }
    })
</script>
