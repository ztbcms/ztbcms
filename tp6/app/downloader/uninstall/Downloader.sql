DELETE FROM `cms_cron` WHERE `cron_file` IN (
    'app\\downloader\\cronscript\\DownloaderImplementScript',
    'app\\downloader\\cronscript\\DownloaderProcessTimeoutScript',
    'app\\downloader\\cronscript\\DownloaderRetryScript'
);
DELETE FROM `cms_config` WHERE `varname` IN ('downloader_retry_switch', 'downloader_retry_num', 'downloader_timeout', 'downloader_domain');
DROP TABLE IF EXISTS `cms_downloader`;
