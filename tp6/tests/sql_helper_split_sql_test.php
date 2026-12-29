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
        && strpos($edgeRes[1], 'INNER JOIN `ztb_b` ON `ztb_a`.`id` = `ztb_b`.`aid`') !== false
        && strpos($edgeRes[1], 'cms_ignored') === false,
        'FROM/JOIN 表前缀替换（含表限定名）或块注释过滤异常: ' . $edgeRes[1]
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

    // 5. 回归验证 Codex R1 复现的 4 类场景（JOIN 限定名、函数/表达式字段保护、混合多表与 ALTER RENAME、CRLF 字面量保真）
    $joinQualifiedRes = SqlHelper::splitSQL(
        "SELECT cms_a.id FROM cms_a JOIN cms_b ON cms_a.id = cms_b.aid;\n"
        . "SELECT cms_a.id FROM cms_a AS cms_alias JOIN cms_b ON cms_alias.id = cms_b.aid;\n"
        . "SELECT * FROM cms_a JOIN cms_b ON 1=1, cms_c;\n"
        . "UPDATE cms_a SET cms_title = REPLACE(cms_title, 1, 2) WHERE EXTRACT(YEAR FROM cms_date) = 2026 AND name LIKE cms_pattern;\n"
        . "ALTER TABLE cms_a RENAME TO cms_b;\n"
        . "ALTER TABLE cms_a RENAME AS cms_b;\n"
        . "ALTER TABLE cms_a RENAME COLUMN cms_old_col TO cms_new_col;\n"
        . "ALTER TABLE cms_a RENAME INDEX cms_old_idx TO cms_new_idx;\n"
        . "SELECT 'a\r\nb', 'c\rd';\n"
        . "CREATE TABLE cms_copy LIKE cms_origin;",
        'ztb_'
    );
    assertSqlHelper(
        $joinQualifiedRes[0] === 'SELECT ztb_a.id FROM ztb_a JOIN ztb_b ON ztb_a.id = ztb_b.aid',
        'JOIN 表限定名未同步替换: ' . $joinQualifiedRes[0]
    );
    assertSqlHelper(
        $joinQualifiedRes[1] === 'SELECT cms_a.id FROM ztb_a AS cms_alias JOIN ztb_b ON cms_alias.id = ztb_b.aid',
        '显式别名场景不应误替换别名或旧表名引用: ' . $joinQualifiedRes[1]
    );
    assertSqlHelper(
        $joinQualifiedRes[2] === 'SELECT * FROM ztb_a JOIN ztb_b ON 1=1, ztb_c',
        'JOIN 后逗号多表列表漏替换: ' . $joinQualifiedRes[2]
    );
    assertSqlHelper(
        $joinQualifiedRes[3] === 'UPDATE ztb_a SET cms_title = REPLACE(cms_title, 1, 2) WHERE EXTRACT(YEAR FROM cms_date) = 2026 AND name LIKE cms_pattern',
        'REPLACE()/EXTRACT()/LIKE 中的字段名被误替换: ' . $joinQualifiedRes[3]
    );
    assertSqlHelper(
        $joinQualifiedRes[4] === 'ALTER TABLE ztb_a RENAME TO ztb_b',
        'ALTER TABLE ... RENAME TO 目标表漏替换: ' . $joinQualifiedRes[4]
    );
    assertSqlHelper(
        $joinQualifiedRes[5] === 'ALTER TABLE ztb_a RENAME AS ztb_b',
        'ALTER TABLE ... RENAME AS 目标表漏替换: ' . $joinQualifiedRes[5]
    );
    assertSqlHelper(
        $joinQualifiedRes[6] === 'ALTER TABLE ztb_a RENAME COLUMN cms_old_col TO cms_new_col',
        'ALTER TABLE ... RENAME COLUMN 不应误替换列名: ' . $joinQualifiedRes[6]
    );
    assertSqlHelper(
        $joinQualifiedRes[7] === 'ALTER TABLE ztb_a RENAME INDEX cms_old_idx TO cms_new_idx',
        'ALTER TABLE ... RENAME INDEX 不应误替换索引名: ' . $joinQualifiedRes[7]
    );
    assertSqlHelper(
        $joinQualifiedRes[8] === "SELECT 'a\r\nb', 'c\rd'",
        '字符串字面量内部 CRLF/CR 不应被归一化: ' . json_encode($joinQualifiedRes[8])
    );
    assertSqlHelper(
        $joinQualifiedRes[9] === 'CREATE TABLE ztb_copy LIKE ztb_origin',
        'CREATE TABLE ... LIKE 源表漏替换: ' . $joinQualifiedRes[9]
    );

    // 6. 回归验证 Codex R2 复现的 5 类 SqlHelper 场景
    $r2Res = SqlHelper::splitSQL(
        "REPLACE `cms_a` VALUES (1);\n"
        . "INSERT INTO cms_a.cms_a VALUES (1);\n"
        . "SELECT cms_a.id FROM cms_a JOIN cms_a AS p ON cms_a.parent_id=p.id;\n"
        . "SELECT cms_a.id FROM cms_a AS cms_a;\n"
        . "CREATE TABLE cms_copy AS SELECT * FROM cms_a WHERE name LIKE cms_pattern;\n"
        . "ALTER TABLE `cms_a` RENAME `cms_b`;",
        'ztb_'
    );
    assertSqlHelper(
        $r2Res[0] === 'REPLACE `ztb_a` VALUES (1)',
        'REPLACE 省略 INTO 反引号表名漏替换: ' . $r2Res[0]
    );
    assertSqlHelper(
        $r2Res[1] === 'INSERT INTO cms_a.ztb_a VALUES (1)',
        '两段式 schema.table 不应误替换与表同名的 schema 名: ' . $r2Res[1]
    );
    assertSqlHelper(
        $r2Res[2] === 'SELECT ztb_a.id FROM ztb_a JOIN ztb_a AS p ON ztb_a.parent_id=p.id',
        '自连接未别名主表限定引用漏替换: ' . $r2Res[2]
    );
    assertSqlHelper(
        $r2Res[3] === 'SELECT cms_a.id FROM ztb_a AS cms_a',
        '同名显式别名引用不应被误替换: ' . $r2Res[3]
    );
    assertSqlHelper(
        $r2Res[4] === 'CREATE TABLE ztb_copy AS SELECT * FROM ztb_a WHERE name LIKE cms_pattern',
        'CREATE TABLE AS SELECT 中 WHERE LIKE 字段名被误替换: ' . $r2Res[4]
    );
    assertSqlHelper(
        $r2Res[5] === 'ALTER TABLE `ztb_a` RENAME `ztb_b`',
        'ALTER TABLE 直接 RENAME 反引号表名漏替换: ' . $r2Res[5]
    );

    // 7. 回归验证 Codex R3 复现的子查询作用域隔离、派生表同名别名遮蔽、UNION 分支隔离与括号包裹 CTAS LIKE 场景
    $r3Res = SqlHelper::splitSQL(
        "SELECT cms_a.id FROM cms_a WHERE EXISTS (SELECT 1 FROM cms_a AS cms_a);\n"
        . "SELECT cms_a.id FROM cms_a WHERE EXISTS (SELECT 1 FROM cms_a AS cms_a WHERE cms_a.id = 1);\n"
        . "SELECT cms_a.id FROM cms_a AS cms_a WHERE EXISTS (SELECT 1 FROM cms_a WHERE cms_a.id = 1);\n"
        . "SELECT cms_a.id FROM cms_a WHERE EXISTS (SELECT 1 FROM cms_b WHERE cms_b.aid = cms_a.id);\n"
        . "SELECT cms_a.id FROM cms_a WHERE EXISTS (SELECT 1 FROM cms_a AS p WHERE cms_a.id = p.parent_id);\n"
        . "SELECT cms_a.id FROM cms_a UNION ALL SELECT cms_a.id FROM cms_a AS cms_a;\n"
        . "SELECT cms_a.id FROM cms_a WHERE EXISTS (SELECT 1 FROM (SELECT 1 AS id) AS cms_a WHERE cms_a.id = 1);\n"
        . "CREATE TABLE cms_copy (SELECT * FROM cms_a WHERE name LIKE cms_pattern);\n"
        . "CREATE TABLE cms_copy ((SELECT * FROM cms_a WHERE name LIKE cms_pattern));\n"
        . "CREATE TABLE cms_copy (LIKE cms_origin);",
        'ztb_'
    );
    $expectedR3Res = [
        'SELECT ztb_a.id FROM ztb_a WHERE EXISTS (SELECT 1 FROM ztb_a AS cms_a)',
        'SELECT ztb_a.id FROM ztb_a WHERE EXISTS (SELECT 1 FROM ztb_a AS cms_a WHERE cms_a.id = 1)',
        'SELECT cms_a.id FROM ztb_a AS cms_a WHERE EXISTS (SELECT 1 FROM ztb_a WHERE ztb_a.id = 1)',
        'SELECT ztb_a.id FROM ztb_a WHERE EXISTS (SELECT 1 FROM ztb_b WHERE ztb_b.aid = ztb_a.id)',
        'SELECT ztb_a.id FROM ztb_a WHERE EXISTS (SELECT 1 FROM ztb_a AS p WHERE ztb_a.id = p.parent_id)',
        'SELECT ztb_a.id FROM ztb_a UNION ALL SELECT cms_a.id FROM ztb_a AS cms_a',
        'SELECT ztb_a.id FROM ztb_a WHERE EXISTS (SELECT 1 FROM (SELECT 1 AS id) AS cms_a WHERE cms_a.id = 1)',
        'CREATE TABLE ztb_copy (SELECT * FROM ztb_a WHERE name LIKE cms_pattern)',
        'CREATE TABLE ztb_copy ((SELECT * FROM ztb_a WHERE name LIKE cms_pattern))',
        'CREATE TABLE ztb_copy (LIKE ztb_origin)',
    ];
    assertSqlHelper(
        $r3Res === $expectedR3Res,
        'R3 作用域隔离或括号 CTAS LIKE 替换结果不符合预期: ' . json_encode($r3Res, JSON_UNESCAPED_UNICODE)
    );

    // 使用 SQLite 内存库实跑 R3-#2 转换后的 SELECT 查询，验证无 unknown column 等运行期错误
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE ztb_a (id INTEGER PRIMARY KEY, parent_id INTEGER, name TEXT, cms_pattern TEXT)');
    $pdo->exec('CREATE TABLE ztb_b (id INTEGER PRIMARY KEY, aid INTEGER)');
    $pdo->exec("INSERT INTO ztb_a (id, parent_id, name, cms_pattern) VALUES (1, 2, 'alpha', 'a%'), (2, NULL, 'beta', 'b%')");
    $pdo->exec('INSERT INTO ztb_b (id, aid) VALUES (10, 1)');
    for ($idx = 0; $idx <= 6; $idx++) {
        $rows = $pdo->query($r3Res[$idx])->fetchAll(PDO::FETCH_ASSOC);
        assertSqlHelper(!empty($rows), sprintf('R3 SQLite 执行第 %d 条查询应返回数据: %s', $idx, $r3Res[$idx]));
    }

    // 8. 回归验证仓库内核心安装 SQL（cms.sql 及模块安装/卸载 SQL）所有表名前缀均被完整替换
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
