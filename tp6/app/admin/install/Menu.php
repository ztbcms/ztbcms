<?php

return [
    //清除缓存
    [
        "parentid" => 0,
        "name" => "清除缓存",
        "route" => "admin/Cache/cache",
        "type" => 1, // 是否需要权限验证 0否 1是
        "status" => 0,// 是否在左侧栏中展示 0否 1是
        "remark" => "",
        "child" => []
    ],
    [
        "parentid" => 0,
        "name" => "执行清除缓存",
        "route" => "admin/Cache/clear",
        "type" => 1,
        "status" => 0,
        "remark" => "",
        "child" => []
    ],
    // 概览
    [
        "parentid" => 0,
        "name" => "概览",
        "route" => "admin/Main/index",
        "type" => 1,
        "status" => 1,
        "child" => []
    ],
    // 消息
    [
        "parentid" => 0,
        "name" => "消息",
        "route" => "admin/AdminMessage/index",
        "type" => 0,
        "status" => 1,
        "icon" => "icon-icon-test",
        "child" => [
            [
                "route" => "admin/AdminMessage/index",
                "type" => 1,
                "status" => 1,
                "name" => "所有消息",
            ],
            [
                "route" => "admin/AdminMessage/noRead",
                "type" => 1,
                "status" => 1,
                "name" => "未读消息",
            ],
            [
                "route" => "admin/AdminMessage/system",
                "type" => 1,
                "status" => 1,
                "name" => "系统消息",
            ],
            [
                "route" => "admin/AdminMessage/sendMessage",
                "type" => 1,
                "status" => 1,
                "name" => "发送后台消息",
            ],
            [
                "route" => "admin/AdminMessage/createMessage",
                "type" => 1,
                "status" => 0,
                "name" => "提交发送后台消息",
            ],
        ]
    ],

    // 我的面板
    [
        "parentid" => 0,
        "name" => "我的面板",
        "route" => "admin/AdminManager/myInfo",
        "type" => 0,
        "status" => 1,
        "icon" => "icon-yonghu",
        "child" => [
            [
                "route" => "admin/AdminManager/myBasicsInfo",
                "type" => 1,
                "status" => 1,
                "name" => "修改个人信息",
            ],
            [
                "route" => "admin/AdminManager/changePassword",
                "type" => 1,
                "status" => 1,
                "name" => "修改密码",
            ],

        ]
    ],

    // 设置
    [
        "parentid" => 0,
        "name" => "设置",
        "route" => "admin/Setting/index",
        "type" => 0,
        "status" => 1,
        "remark" => "",
        "icon" => "icon-icon_setting",
        "child" => [
            // 菜单管理
            [
                "name" => "菜单管理",
                "route" => "admin/Menu/index",
                "type" => 1,
                "status" => 1,
                "child" => [
                    [
                        "route" => "admin/Menu/menuList",
                        "type" => 1,
                        "status" => 0,
                        "name" => "菜单列表查询",
                    ],
                    [
                        "route" => "admin/Menu/updateSort",
                        "type" => 1,
                        "status" => 0,
                        "name" => "菜单排序",
                    ],
                    [
                        "route" => "admin/Menu/menuAdd",
                        "type" => 1,
                        "status" => 0,
                        "name" => "添加菜单",
                    ],
                    [
                        "route" => "admin/Menu/menuEdit",
                        "type" => 1,
                        "status" => 0,
                        "name" => "编辑菜单",
                    ],
                    [
                        "route" => "admin/Menu/menuDelete",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除菜单",
                    ],
                ]
            ],
            //管理员管理
            [
                "parentid" => 0,
                "name" => "管理员管理",
                "route" => "admin/AdminManager/index",
                "type" => 0,
                "status" => 1,
                "child" => [
                    [
                        "route" => "admin/AdminManager/index",
                        "type" => 1,
                        "status" => 1,
                        "name" => "管理员列表",
                    ],
                    [
                        "route" => "admin/AdminManager/managerAdd",
                        "type" => 1,
                        "status" => 1,
                        "name" => "添加管理员",
                    ],
                    [
                        "route" => "admin/AdminManager/createManager",
                        "type" => 1,
                        "status" => 0,
                        "name" => "提交添加管理员",
                    ],
                    [
                        "route" => "admin/AdminManager/managerEdit",
                        "type" => 1,
                        "status" => 0,
                        "name" => "编辑管理员",
                    ],
                    [
                        "route" => "admin/AdminManager/managerDetail",
                        "type" => 1,
                        "status" => 0,
                        "name" => "管理员详情查询",
                    ],
                    [
                        "route" => "admin/AdminManager/updateManager",
                        "type" => 1,
                        "status" => 0,
                        "name" => "提交编辑管理员",
                    ],
                    [
                        "route" => "admin/AdminManager/managerDelete",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除管理员",
                    ]
                ]
            ],
            // 角色管理
            [
                "parentid" => 0,
                "name" => "角色管理",
                "route" => "admin/Role/index",
                "type" => 0,
                "status" => 1,
                "child" => [
                    [
                        "route" => "admin/Role/index",
                        "type" => 1,
                        "status" => 1,
                        "name" => "角色列表",
                    ],
                    [
                        "route" => "admin/Role/roleAdd",
                        "type" => 1,
                        "status" => 1,
                        "name" => "添加角色",
                    ],
                    [
                        "route" => "admin/Role/createRole",
                        "type" => 1,
                        "status" => 0,
                        "name" => "提交添加角色",
                    ],
                    [
                        "route" => "admin/Role/roleEdit",
                        "type" => 1,
                        "status" => 0,
                        "name" => "编辑角色",
                    ],
                    [
                        "route" => "admin/Role/roleDetail",
                        "type" => 1,
                        "status" => 0,
                        "name" => "角色详情查询",
                    ],
                    [
                        "route" => "admin/Role/updateRole",
                        "type" => 1,
                        "status" => 0,
                        "name" => "提交编辑角色",
                    ],
                    [
                        "route" => "admin/Role/roleDelete",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除角色",
                    ],
                    [
                        "route" => "admin/Role/authorize",
                        "type" => 1,
                        "status" => 0,
                        "name" => "权限设置",
                    ],
                    [
                        "route" => "admin/Role/saveAuthorize",
                        "type" => 1,
                        "status" => 0,
                        "name" => "保存角色授权",
                    ],
                    [
                        "route" => "admin/AdminManager/index",
                        "type" => 1,
                        "status" => 0,
                        "name" => "成员管理",
                    ],
                ]
            ],
            //设置
            [
                "name" => "设置",
                "route" => "admin/Config/index",
                "type" => 0,
                "status" => 1,
                "child" => [
                    [
                        "route" => "admin/Config/index",
                        "type" => 1,
                        "status" => 1,
                        "name" => "站点设置",
                    ],
                    [
                        "route" => "admin/Config/save",
                        "type" => 1,
                        "status" => 0,
                        "name" => "保存站点设置",
                    ],
                    [
                        "route" => "admin/Config/extend",
                        "type" => 1,
                        "status" => 1,
                        "name" => "拓展配置",
                    ],
                    [
                        "route" => "admin/Config/saveExtend",
                        "type" => 1,
                        "status" => 0,
                        "name" => "保存拓展配置",
                    ],
                    [
                        "route" => "admin/Config/editExtend",
                        "type" => 1,
                        "status" => 0,
                        "name" => "添加编辑拓展配置",
                    ],
                    [
                        "route" => "admin/Config/doDeleteExtendField",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除配置字段",
                    ],
                ]
            ],
            //日志
            [
                "name" => "日志管理",
                "route" => "admin/Logs/loginLogList",
                "type" => 0,
                "status" => 1,
                "child" => [
                    [
                        "route" => "admin/Logs/loginLogList",
                        "type" => 1,
                        "status" => 1,
                        "name" => "后台日志",
                    ],
                    [
                        "route" => "admin/Logs/deleteLoginLog",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除登录日志",
                    ],
                    [
                        "route" => "admin/Logs/adminOperationLogList",
                        "type" => 1,
                        "status" => 1,
                        "name" => "后台操作日志",
                    ],
                    [
                        "route" => "admin/Logs/setOperationLog",
                        "type" => 1,
                        "status" => 0,
                        "name" => "操作日志设置页",
                    ],
                    [
                        "route" => "admin/Logs/updateOperationConfig",
                        "type" => 1,
                        "status" => 0,
                        "name" => "更新操作日志配置",
                    ],
                    [
                        "route" => "admin/Logs/deleteAdminOperationLog",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除操作日志",
                    ],
                    [
                        "route"  => "admin/Logs/userOperateLog",
                        "type"   => 1,
                        "status" => 1,
                        "name"   => "用户操作日志",
                    ],
                ]
            ],
        ]
    ],
    // 模块
    [
        "parentid" => 0,
        "name" => "模块",
        "route" => "admin/Module/index",
        "type" => 0,
        "status" => 1,
        "icon" => "icon-icon_subordinate",
        "child" => [
            [
                "route" => "admin/Module/index",
                "type" => 1,
                "status" => 1,
                "name" => "本地模块",
                "remark" => "",
                "child" => []
            ],
            [
                "route" => "admin/Module/install",
                "type" => 1,
                "status" => 0,
                "name" => "模块安装详情页",
            ],
            [
                "route" => "admin/Module/doInstallModule",
                "type" => 1,
                "status" => 0,
                "name" => "安装模块",
            ],
            [
                "route" => "admin/Module/doUninstallModule",
                "type" => 1,
                "status" => 0,
                "name" => "卸载模块",
            ],
        ]
    ],
    // 系统管理（原 common/install/Menu.php 迁入）
    [
        "parentid" => 0,
        "route" => "admin/cron.dashboard/index",
        "type" => 0,
        "status" => 1,
        "name" => "系统管理",
        "remark" => "",
        "icon" => "icon-empty",
        "child" => [
            [
                "route" => "admin/cron.dashboard/index",
                "type" => 0,
                "status" => 1,
                "name" => "计划任务",
                "child" => [
                    [
                        "route" => "admin/cron.dashboard/index",
                        "type" => 1,
                        "status" => 1,
                        "name" => "概况",
                    ],
                    [
                        "route" => "admin/cron.dashboard/setCronEnable",
                        "type" => 1,
                        "status" => 0,
                        "name" => "启停计划任务",
                    ],
                    [
                        "route" => "admin/cron.dashboard/setCronSecretKey",
                        "type" => 1,
                        "status" => 0,
                        "name" => "更新调度密钥",
                    ],
                    [
                        "route" => "admin/cron.dashboard/cron",
                        "type" => 1,
                        "status" => 1,
                        "name" => "任务列表",
                    ],
                    [
                        "route" => "admin/cron.dashboard/addOrEditCron",
                        "type" => 1,
                        "status" => 0,
                        "name" => "新增编辑任务",
                    ],
                    [
                        "route" => "admin/cron.dashboard/submitCron",
                        "type" => 1,
                        "status" => 0,
                        "name" => "保存计划任务",
                    ],
                    [
                        "route" => "admin/cron.dashboard/runAction",
                        "type" => 1,
                        "status" => 0,
                        "name" => "执行任务",
                    ],
                    [
                        "route" => "admin/cron.dashboard/deleteCron",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除任务",
                    ],
                    [
                        "route" => "admin/cron.dashboard/schedulingLog",
                        "type" => 1,
                        "status" => 0,
                        "name" => "调度日志",
                    ],
                    [
                        "route" => "admin/cron.dashboard/cronLog",
                        "type" => 1,
                        "status" => 0,
                        "name" => "任务日志",
                    ],
                ],
            ],
            [
                "route" => "admin/queue.dashboard/index",
                "type" => 0,
                "status" => 1,
                "name" => "队列监控",
                "child" => [
                    [
                        "route" => "admin/queue.dashboard/index",
                        "type" => 1,
                        "status" => 1,
                        "name" => "概况",
                    ],
                    [
                        "route" => "admin/queue.dashboard/monitorLog",
                        "type" => 1,
                        "status" => 1,
                        "name" => "执行记录",
                    ],
                    [
                        "route" => "admin/queue.dashboard/monitorDetail",
                        "type" => 1,
                        "status" => 0,
                        "name" => "执行记录详情",
                    ],
                    [
                        "route" => "admin/queue.dashboard/failedJobs",
                        "type" => 1,
                        "status" => 1,
                        "name" => "失败任务",
                    ],
                    [
                        "route" => "admin/queue.dashboard/failedJobDetail",
                        "type" => 1,
                        "status" => 0,
                        "name" => "失败任务详情",
                    ],
                    [
                        "route" => "admin/queue.dashboard/retryFailedJob",
                        "type" => 1,
                        "status" => 0,
                        "name" => "重试失败任务",
                    ],
                    [
                        "route" => "admin/queue.dashboard/deleteFailedJob",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除失败任务",
                    ],
                ],
            ],
            [
                "route" => "admin/upload.upload/setting",
                "type" => 0,
                "status" => 1,
                "name" => "上传管理",
                "child" => [
                    [
                        "route" => "admin/upload.upload/setting",
                        "type" => 1,
                        "status" => 1,
                        "name" => "上传配置",
                    ],
                    [
                        "route" => "admin/upload.upload/saveSetting",
                        "type" => 1,
                        "status" => 0,
                        "name" => "保存上传配置",
                    ],
                    [
                        "route" => "admin/upload.upload/attachments",
                        "type" => 1,
                        "status" => 1,
                        "name" => "附件管理",
                    ],
                    [
                        "route" => "admin/upload.upload/deleteAttachment",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除附件",
                    ],
                    [
                        "route" => "admin/upload.upload/batchDeleteAttachments",
                        "type" => 1,
                        "status" => 0,
                        "name" => "批量删除附件",
                    ],
                    [
                        "route" => "admin/upload.upload/getUploadToken",
                        "type" => 1,
                        "status" => 0,
                        "name" => "获取上传凭证",
                    ],
                    [
                        "route" => "admin/upload.panel/deleteFiles",
                        "type" => 1,
                        "status" => 0,
                        "name" => "面板删除附件",
                    ],
                    [
                        "route" => "admin/upload.panel/moveGalleryGroup",
                        "type" => 1,
                        "status" => 0,
                        "name" => "面板移动附件分组",
                    ],
                    [
                        "route" => "admin/upload.panel/addGalleryGroup",
                        "type" => 1,
                        "status" => 0,
                        "name" => "面板新增附件分组",
                    ],
                    [
                        "route" => "admin/upload.panel/editGalleryGroup",
                        "type" => 1,
                        "status" => 0,
                        "name" => "面板编辑附件分组",
                    ],
                    [
                        "route" => "admin/upload.panel/delGalleryGroup",
                        "type" => 1,
                        "status" => 0,
                        "name" => "面板删除附件分组",
                    ],
                ],
            ],
            [
                "route" => "admin/email.Email/config",
                "type" => 0,
                "status" => 1,
                "name" => "邮件服务",
                "child" => [
                    [
                        "route" => "admin/email.Email/config",
                        "type" => 1,
                        "status" => 1,
                        "name" => "配置",
                    ],
                    [
                        "route" => "admin/email.Email/saveConfig",
                        "type" => 1,
                        "status" => 0,
                        "name" => "保存邮件配置",
                    ],
                    [
                        "route" => "admin/email.Email/sendLog",
                        "type" => 1,
                        "status" => 1,
                        "name" => "发送日志",
                    ],
                    [
                        "route" => "admin/email.Email/sendEmail",
                        "type" => 1,
                        "status" => 0,
                        "name" => "发送邮件",
                    ],
                    [
                        "route" => "admin/email.Email/doSendEmail",
                        "type" => 1,
                        "status" => 0,
                        "name" => "执行发送邮件",
                    ],
                ],
            ],
            [
                "route" => "admin/redis.Admin/dashboard",
                "type" => 1,
                "status" => 1,
                "name" => "Redis管理",
                "child" => [],
            ],
        ],
    ],

];
