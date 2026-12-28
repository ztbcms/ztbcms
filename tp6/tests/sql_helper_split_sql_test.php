<?php

use app\common\libs\helper\SqlHelper;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

/**
 * 断言条件成立
 *
 * @param bool $condition
 * @param string $message
 * @return void
 */
function assertSqlHelper(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$exitCode = 0;

try {
    // 1. 验证默认前缀 cms_ 不触发替换，且能保留数据中的 cms_（统一去除尾分号，保留多行结构）
    $rawWithDefaultPrefix = <<<'SQL'
-- Table structure for cms_config
DROP TABLE IF EXISTS `cms_config`;
CREATE TABLE `cms_config` (
  `id` int(11) NOT NULL,
  `cms_key` varchar(64) NOT NULL DEFAULT 'cms_default'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `cms_config` VALUES ('1', 'cms_sitename');
SQL;

    $defaultRes = SqlHelper::splitSQL($rawWithDefaultPrefix, 'cms_');
    assertSqlHelper(count($defaultRes) === 3, '默认前缀切分语句数量应为 3');
    assertSqlHelper($defaultRes[0] === 'DROP TABLE IF EXISTS `cms_config`', '默认前缀 DROP 语句不匹配');
    assertSqlHelper(strpos($defaultRes[1], 'CREATE TABLE `cms_config`') === 0, '默认前缀 CREATE 语句不匹配');
    assertSqlHelper(strpos($defaultRes[1], "\n") !== false, '默认前缀 CREATE 语句应保留换行避免 token 粘连');
    assertSqlHelper($defaultRes[2] === "INSERT INTO `cms_config` VALUES ('1', 'cms_sitename')", '默认前缀 INSERT 语句不匹配');

    // 2. 验证自定义前缀仅替换表名位置的 cms_，不污染数据内容、字段名与注释
    $sampleSql = <<<'SQL'
-- Table structure for cms_demo
# Another comment with cms_demo
DROP TABLE IF EXISTS `cms_demo`;
CREATE TABLE IF NOT EXISTS `cms_demo` (
  `id` int(11) NOT NULL,
  `cms_field` varchar(64) DEFAULT 'cms_default' COMMENT '字段注释 cms_note',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `cms_demo` (`id`, `cms_field`) VALUES (1, '数据内容包含 cms_ 不会被替换, CREATE TABLE `cms_fake` 也不会被替换');
INSERT IGNORE INTO `cms_demo` VALUES (2, 'cms_ignore_value');
REPLACE INTO cms_demo VALUES (3, 'cms_replace_value');
UPDATE `cms_demo` SET `cms_field` = 'cms_updated' WHERE `cms_field` = 'cms_default';
DELETE FROM `cms_demo` WHERE `cms_field` = 'cms_updated';
ALTER TABLE `cms_demo` ADD COLUMN `cms_extra` varchar(32) DEFAULT 'cms_val';
TRUNCATE TABLE `cms_demo`;
SQL;

    $customRes = SqlHelper::splitSQL($sampleSql, 'ztb_');
    $expectedCustomRes = [
        'DROP TABLE IF EXISTS `ztb_demo`',
        "CREATE TABLE IF NOT EXISTS `ztb_demo` (\n  `id` int(11) NOT NULL,\n  `cms_field` varchar(64) DEFAULT 'cms_default' COMMENT '字段注释 cms_note',\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "INSERT INTO `ztb_demo` (`id`, `cms_field`) VALUES (1, '数据内容包含 cms_ 不会被替换, CREATE TABLE `cms_fake` 也不会被替换')",
        "INSERT IGNORE INTO `ztb_demo` VALUES (2, 'cms_ignore_value')",
        "REPLACE INTO ztb_demo VALUES (3, 'cms_replace_value')",
        "UPDATE `ztb_demo` SET `cms_field` = 'cms_updated' WHERE `cms_field` = 'cms_default'",
        "DELETE FROM `ztb_demo` WHERE `cms_field` = 'cms_updated'",
        "ALTER TABLE `ztb_demo` ADD COLUMN `cms_extra` varchar(32) DEFAULT 'cms_val'",
        'TRUNCATE TABLE `ztb_demo`',
    ];
    assertSqlHelper($customRes === $expectedCustomRes, '自定义前缀替换结果与预期不一致: ' . json_encode($customRes, JSON_UNESCAPED_UNICODE));

    // 3. 验证空表前缀（''）能够正确移除表名 cms_ 前缀而不影响数据内容
    $emptyPrefixRes = SqlHelper::splitSQL("INSERT INTO `cms_config` VALUES ('1', 'cms_value');\n", '');
    assertSqlHelper(
        $emptyPrefixRes === ["INSERT INTO `config` VALUES ('1', 'cms_value')"],
        '空前缀替换结果不符合预期'
    );

    // 4. 验证词法边界：分号尾空格、字符串内分号换行、多行无尾空格、缩进注释、块注释、条件注释、负号续行、引号转义
    $edgeSql = "\xEF\xBB\xBF"
        . "  -- indented line comment with ; inside\n"
        . "  # indented hash comment\n"
        . "UPDATE cms_a\n"
        . "SET x = 1;   \n"
        . "SELECT 'line1;\nline2', \"dquote\\\";\\nnext\", 'it''s;ok'\n"
        . "-2\n"
        . "FROM `cms_a`\n"
        . "/* block comment with ; and cms_ignored */\n"
        . "INNER JOIN `cms_b` ON `cms_a`.`id` = `cms_b`.`aid`;\n"
        . "/*!40101 SET NAMES utf8mb4 */;\n"
        . "CREATE INDEX `idx_cms_name` ON `cms_users` (`cms_name`);\n"
        . "DROP TABLE IF EXISTS `cms_one`, `cms_two`;\n"
        . "CREATE TABLE `cms_child` (\n"
        . "  `id` int(11) NOT NULL,\n"
        . "  `parent_id` int(11) NOT NULL,\n"
        . "  CONSTRAINT `fk_cms_parent` FOREIGN KEY (`parent_id`) REFERENCES `cms_parent` (`id`)\n"
        . ");\n"
        . "INSERT INTO `my_db`.`cms_log` (`msg`) VALUES ('ok');\n"
        . "RENAME TABLE `cms_old_a` TO `cms_new_a`, `cms_old_b` TO `cms_new_b`;\n";

    $edgeRes = SqlHelper::splitSQL($edgeSql, 'ztb_');
    assertSqlHelper(count($edgeRes) === 8, '边界 SQL 切分数量应为 8，实际为 ' . count($edgeRes) . ': ' . json_encode($edgeRes, JSON_UNESCAPED_UNICODE));
    assertSqlHelper($edgeRes[0] === "UPDATE ztb_a\nSET x = 1", '多行无尾空格且分号带尾空格的 UPDATE 语句切分/替换错误: ' . $edgeRes[0]);
    assertSqlHelper(
        strpos($edgeRes[1], "'line1;\nline2'") !== false
        && strpos($edgeRes[1], '"dquote\";\\nnext"') !== false
        && strpos($edgeRes[1], "'it''s;ok'") !== false,
        '字符串字面量内的分号换行或转义被破坏: ' . $edgeRes[1]
    );
    assertSqlHelper(strpos($edgeRes[1], "\n-2\n") !== false, '负号续行不应被误判为 -- 注释而删除: ' . $edgeRes[1]);
    assertSqlHelper(
        strpos($edgeRes[1], 'FROM `ztb_a`') !== false
        && strpos($edgeRes[1], 'INNER JOIN `ztb_b`') !== false
        && strpos($edgeRes[1], 'cms_ignored') === false,
        'FROM/JOIN 表前缀替换或块注释过滤异常: ' . $edgeRes[1]
    );
    assertSqlHelper($edgeRes[2] === '/*!40101 SET NAMES utf8mb4 */', 'MySQL 条件注释应被保留: ' . $edgeRes[2]);
    assertSqlHelper(
        $edgeRes[3] === 'CREATE INDEX `idx_cms_name` ON `ztb_users` (`cms_name`)',
        'CREATE INDEX ON 表前缀替换错误（不应改索引名与列名）: ' . $edgeRes[3]
    );
    assertSqlHelper(
        $edgeRes[4] === 'DROP TABLE IF EXISTS `ztb_one`, `ztb_two`',
        'DROP TABLE 多表前缀替换错误: ' . $edgeRes[4]
    );
    assertSqlHelper(
        strpos($edgeRes[5], 'CREATE TABLE `ztb_child`') === 0
        && strpos($edgeRes[5], 'REFERENCES `ztb_parent`') !== false
        && strpos($edgeRes[5], '`fk_cms_parent`') !== false,
        'REFERENCES 外键引用表前缀替换错误: ' . $edgeRes[5]
    );
    assertSqlHelper(
        $edgeRes[6] === "INSERT INTO `my_db`.`ztb_log` (`msg`) VALUES ('ok')",
        '库名.表名 前缀替换错误: ' . $edgeRes[6]
    );
    assertSqlHelper(
        $edgeRes[7] === 'RENAME TABLE `ztb_old_a` TO `ztb_new_a`, `ztb_old_b` TO `ztb_new_b`',
        'RENAME TABLE 多表前缀替换错误: ' . $edgeRes[7]
    );

    // 5. 回归验证仓库内核心安装 SQL（cms.sql 及模块安装/卸载 SQL）所有表名前缀均被完整替换
    $sqlFiles = [
        dirname(__DIR__) . '/app/install/data/cms.sql',
        dirname(__DIR__) . '/app/common/install/Common.sql',
        dirname(__DIR__) . '/app/common/uninstall/Common.sql',
        dirname(__DIR__) . '/app/downloader/install/Downloader.sql',
        dirname(__DIR__) . '/app/downloader/uninstall/Downloader.sql',
    ];
    foreach ($sqlFiles as $sqlFile) {
        assertSqlHelper(is_file($sqlFile), 'SQL 文件不存在: ' . $sqlFile);
        $statements = SqlHelper::splitSQL((string) file_get_contents($sqlFile), 'ztb_');
        assertSqlHelper(!empty($statements), 'SQL 文件切分结果不应为空: ' . $sqlFile);
        foreach ($statements as $index => $statement) {
            assertSqlHelper(
                strpos($statement, 'cms_') === false,
                sprintf('文件 %s 第 %d 条语句仍残留未替换的 cms_: %s', basename($sqlFile), $index, $statement)
            );
        }
    }

    echo "sql_helper_split_sql_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    $exitCode = 1;
}

exit($exitCode);
