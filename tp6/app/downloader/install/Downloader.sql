CREATE TABLE IF NOT EXISTS `cms_downloader`  (
    `downloader_id` int(15) unsigned NOT NULL AUTO_INCREMENT,
    `downloader_url` text COMMENT '下载链接',
    `downloader_url_hash` varchar(255) DEFAULT NULL COMMENT '下载链接Hash',
    `downloader_state` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '下载状态 （10待下载 20下载中  30下载成功 40下载失败）',
    `downloader_result` varchar(255) NOT NULL DEFAULT '' COMMENT '下载结果',
    `downloader_duration` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '下载时长',
    `process_start_time` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '下载开始时间',
    `process_end_time` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '下载结束时间',
    `file_name` varchar(255) NOT NULL DEFAULT '' COMMENT '文件名称',
    `file_path` varchar(255) NOT NULL DEFAULT '' COMMENT '文件路径',
    `file_url` varchar(255) NOT NULL DEFAULT '' COMMENT '文件访问地址',
    `file_thumb` varchar(256) NOT NULL DEFAULT '' COMMENT '文件缩略图',
    `file_hash` varchar(255) NOT NULL DEFAULT '' COMMENT '文件md5',
    `file_size` int(11) NOT NULL DEFAULT '0' COMMENT '文件大小(bytes)',
    `file_ext` varchar(32) NOT NULL DEFAULT '' COMMENT '文件扩展名',
    `downloader_implement_num` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '下载执行次数',
    `downloader_next_implement_time` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '下一次执行的时间',
    `create_time` int(11) unsigned DEFAULT '0' COMMENT '上传时间',
    `update_time` int(11) DEFAULT '0' COMMENT '更新时间',
    `delete_time` int(11) DEFAULT '0' COMMENT '删除时间',
    PRIMARY KEY (`downloader_id`) USING BTREE,
    UNIQUE KEY `downloader_url_hash` (`downloader_url_hash`),
    KEY `file_hash` (`file_hash`),
    KEY `idx_state_process_start_id` (`downloader_state`, `process_start_time`, `downloader_id`),
    KEY `idx_state_id` (`downloader_state`, `downloader_id`),
    KEY `idx_create_time` (`create_time`)
) ENGINE = InnoDB CHARACTER SET = utf8mb4 ROW_FORMAT=DYNAMIC COMMENT='下载中心';

INSERT IGNORE INTO `cms_config` (`varname`, `info`, `groupid`, `value`) VALUES
    ('downloader_retry_switch', '下载中心-任务启动失败是否重启', '1', '0'),
    ('downloader_retry_num', '下载中心-重启的次数', '1', '3'),
    ('downloader_timeout', '下载中心-下载超时时间（秒）', '1', '300'),
    ('downloader_domain', '下载中心-访问域名', '1', '');
