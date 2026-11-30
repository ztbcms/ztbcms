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
            ],
            [
                "route" => "downloader/Panel/index",
                "type" => 1,
                "status" => 1,
                "name" => "下载中心",
            ],
            [
                "route" => "downloader/Log/index",
                "type" => 1,
                "status" => 1,
                "name" => "下载记录",
            ],
        ]
    ],
];
