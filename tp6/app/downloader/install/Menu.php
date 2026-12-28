<?php

return [
    [
        "parentid" => null,
        "route" => "downloader/Panel/index",
        "type" => 0,
        "status" => 1,
        "name" => "下载中心",
        "child" => [
            [
                "route" => "downloader/Config/index",
                "type" => 1,
                "status" => 1,
                "name" => "配置",
                "child" => [
                    [
                        "route" => "downloader/Config/save",
                        "type" => 1,
                        "status" => 0,
                        "name" => "保存下载配置",
                    ],
                ],
            ],
            [
                "route" => "downloader/Panel/index",
                "type" => 1,
                "status" => 1,
                "name" => "下载中心",
                "child" => [
                    [
                        "route" => "downloader/Panel/submit",
                        "type" => 1,
                        "status" => 0,
                        "name" => "创建下载任务",
                    ],
                    [
                        "route" => "downloader/Panel/implement",
                        "type" => 1,
                        "status" => 0,
                        "name" => "执行下载任务",
                    ],
                    [
                        "route" => "downloader/Panel/retry",
                        "type" => 1,
                        "status" => 0,
                        "name" => "重试下载任务",
                    ],
                    [
                        "route" => "downloader/Panel/delete",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除下载任务",
                    ],
                ],
            ],
            [
                "route" => "downloader/Log/index",
                "type" => 1,
                "status" => 1,
                "name" => "下载记录",
                "child" => [
                    [
                        "route" => "downloader/Log/implement",
                        "type" => 1,
                        "status" => 0,
                        "name" => "执行下载任务",
                    ],
                    [
                        "route" => "downloader/Log/retry",
                        "type" => 1,
                        "status" => 0,
                        "name" => "重试下载任务",
                    ],
                    [
                        "route" => "downloader/Log/delete",
                        "type" => 1,
                        "status" => 0,
                        "name" => "删除下载任务",
                    ],
                ],
            ],
        ]
    ],
];
