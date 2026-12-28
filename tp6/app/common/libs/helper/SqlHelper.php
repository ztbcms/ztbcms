<?php
/**
 * User: jayinton
 */

namespace app\common\libs\helper;

class SqlHelper
{
    /**
     * 处理 SQL 语句：按词法状态机切分语句、过滤注释并按表名上下文替换默认前缀 cms_
     *
     * @param  string  $sql           原始 SQL
     * @param  string  $table_prefix  目标表前缀
     * @return array
     */
    public static function splitSQL($sql, $table_prefix = 'cms_')
    {
        $sql = (string) $sql;
        if (strncmp($sql, "\xEF\xBB\xBF", 3) === 0) {
            $sql = substr($sql, 3);
        }
        $sql = str_replace(["\r\n", "\r"], "\n", $sql);

        $statements = [];
        $current = '';
        $length = strlen($sql);
        $i = 0;
        $state = 'normal'; // normal | single | double | backtick

        while ($i < $length) {
            $ch = $sql[$i];
            $next = ($i + 1 < $length) ? $sql[$i + 1] : '';

            if ($state === 'single') {
                if ($ch === '\\' && $i + 1 < $length) {
                    $current .= $ch . $next;
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    if ($next === "'") {
                        $current .= "''";
                        $i += 2;
                        continue;
                    }
                    $current .= $ch;
                    $state = 'normal';
                    $i++;
                    continue;
                }
                $current .= $ch;
                $i++;
                continue;
            }

            if ($state === 'double') {
                if ($ch === '\\' && $i + 1 < $length) {
                    $current .= $ch . $next;
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    if ($next === '"') {
                        $current .= '""';
                        $i += 2;
                        continue;
                    }
                    $current .= $ch;
                    $state = 'normal';
                    $i++;
                    continue;
                }
                $current .= $ch;
                $i++;
                continue;
            }

            if ($state === 'backtick') {
                if ($ch === '`') {
                    if ($next === '`') {
                        $current .= '``';
                        $i += 2;
                        continue;
                    }
                    $current .= $ch;
                    $state = 'normal';
                    $i++;
                    continue;
                }
                $current .= $ch;
                $i++;
                continue;
            }

            // normal 状态：处理注释
            if ($ch === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                if ($i < $length && $sql[$i] === "\n") {
                    $current .= "\n";
                    $i++;
                }
                continue;
            }

            if ($ch === '-' && $next === '-') {
                $after = ($i + 2 < $length) ? $sql[$i + 2] : '';
                if ($after === '' || ctype_space($after)) {
                    while ($i < $length && $sql[$i] !== "\n") {
                        $i++;
                    }
                    if ($i < $length && $sql[$i] === "\n") {
                        $current .= "\n";
                        $i++;
                    }
                    continue;
                }
            }

            if ($ch === '/' && $next === '*') {
                $isConditional = ($i + 2 < $length && $sql[$i + 2] === '!');
                $start = $i;
                $i += 2;
                while ($i < $length) {
                    if ($sql[$i] === '*' && $i + 1 < $length && $sql[$i + 1] === '/') {
                        $i += 2;
                        break;
                    }
                    $i++;
                }
                if ($isConditional) {
                    $current .= substr($sql, $start, $i - $start);
                } else {
                    $current .= ' ';
                }
                continue;
            }

            if ($ch === "'") {
                $current .= $ch;
                $state = 'single';
                $i++;
                continue;
            }

            if ($ch === '"') {
                $current .= $ch;
                $state = 'double';
                $i++;
                continue;
            }

            if ($ch === '`') {
                $current .= $ch;
                $state = 'backtick';
                $i++;
                continue;
            }

            if ($ch === ';') {
                $stmt = trim($current);
                if ($stmt !== '') {
                    if ($table_prefix !== 'cms_') {
                        $stmt = self::replaceTablePrefix($stmt, (string) $table_prefix);
                    }
                    $statements[] = $stmt;
                }
                $current = '';
                $i++;
                continue;
            }

            $current .= $ch;
            $i++;
        }

        $tail = trim($current);
        if ($tail !== '') {
            if ($table_prefix !== 'cms_') {
                $tail = self::replaceTablePrefix($tail, (string) $table_prefix);
            }
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * 基于词法 Token 扫描，全量替换 SQL 语句中表名位置的默认前缀 cms_，
     * 避免误替换字段名、字符串字面量、注释或索引名
     *
     * @param string $sql         单条 SQL 语句
     * @param string $tablePrefix 目标表前缀
     * @return string
     */
    protected static function replaceTablePrefix(string $sql, string $tablePrefix): string
    {
        $tokens = self::tokenize($sql);
        $count = count($tokens);
        $replacements = [];

        $expectTable = false;
        $allowCommaTableList = false;
        $inRenameTable = false;
        $renameExpectTo = false;
        $pendingIndexOn = false;
        $inLockTables = false;
        $lockExpectAliasOrComma = false;

        $skipKeywords = [
            'TEMPORARY', 'IF', 'NOT', 'EXISTS', 'IGNORE',
            'LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'QUICK',
        ];
        $tableListEndKeywords = [
            'WHERE', 'SET', 'VALUES', 'VALUE', 'SELECT', 'JOIN', 'INNER', 'LEFT', 'RIGHT',
            'CROSS', 'NATURAL', 'OUTER', 'STRAIGHT_JOIN', 'ON', 'USING', 'GROUP', 'ORDER',
            'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'FOR', 'INTO', 'PARTITION', 'AS', 'LOCK',
            'INDEX', 'KEY', 'PRIMARY', 'UNIQUE', 'FULLTEXT', 'SPATIAL', 'CONSTRAINT',
        ];

        $getPrevSignificant = function (int $idx) use ($tokens): ?array {
            for ($k = $idx - 1; $k >= 0; $k--) {
                if ($tokens[$k]['type'] !== 'ws' && $tokens[$k]['type'] !== 'comment') {
                    return $tokens[$k];
                }
            }
            return null;
        };

        $getNextSignificantIndex = function (int $idx) use ($tokens, $count): ?int {
            for ($k = $idx + 1; $k < $count; $k++) {
                if ($tokens[$k]['type'] !== 'ws' && $tokens[$k]['type'] !== 'comment') {
                    return $k;
                }
            }
            return null;
        };

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok['type'] === 'ws' || $tok['type'] === 'comment') {
                continue;
            }

            if ($tok['type'] === 'word') {
                $upper = strtoupper($tok['value']);

                if ($pendingIndexOn) {
                    if ($upper === 'ON') {
                        $pendingIndexOn = false;
                        $expectTable = true;
                        $allowCommaTableList = false;
                        continue;
                    }
                    continue;
                }

                if ($inRenameTable) {
                    if ($renameExpectTo && $upper === 'TO') {
                        $renameExpectTo = false;
                        $expectTable = true;
                        continue;
                    }
                }

                if ($expectTable) {
                    if (in_array($upper, $skipKeywords, true)) {
                        continue;
                    }
                    if ($upper === 'TABLE' || $upper === 'TABLES' || $upper === 'INTO' || $upper === 'FROM') {
                        continue;
                    }
                    if ($upper === 'SELECT' || $upper === 'SET') {
                        $expectTable = false;
                        $allowCommaTableList = false;
                        continue;
                    }
                    // 检查是否为 db.table 形式：若下一个非空 token 是 '.'，当前 token 是库名，不替换
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'punct' && $tokens[$nextIdx]['value'] === '.') {
                        continue;
                    }

                    $newToken = self::replacePrefixInIdentifier($tok['value'], $tablePrefix);
                    if ($newToken !== $tok['value']) {
                        $replacements[$i] = $newToken;
                    }
                    $expectTable = false;
                    if ($inRenameTable) {
                        $renameExpectTo = true;
                    } elseif ($inLockTables) {
                        $lockExpectAliasOrComma = true;
                    }
                    continue;
                }

                if ($allowCommaTableList && in_array($upper, $tableListEndKeywords, true) && $upper !== 'AS') {
                    // 仅在不是 JOIN 子句触发时结束列表，后续若本身是 JOIN/FROM 等会重新置位
                    $allowCommaTableList = false;
                }

                // 识别引导表名的 SQL 关键字上下文
                if ($upper === 'DROP') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'INDEX') {
                            $pendingIndexOn = true;
                            $inRenameTable = false;
                            $inLockTables = false;
                            continue;
                        }
                        if ($nextUpper === 'TABLE' || $nextUpper === 'TEMPORARY') {
                            $expectTable = true;
                            $allowCommaTableList = true;
                            $inRenameTable = false;
                            $inLockTables = false;
                            continue;
                        }
                    }
                } elseif ($upper === 'CREATE') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'TABLE' || $nextUpper === 'TEMPORARY') {
                            $expectTable = true;
                            $allowCommaTableList = false;
                            $inRenameTable = false;
                            $inLockTables = false;
                            continue;
                        }
                        if (in_array($nextUpper, ['INDEX', 'UNIQUE', 'FULLTEXT', 'SPATIAL'], true)) {
                            $scanIdx = $nextIdx;
                            $isIndex = ($nextUpper === 'INDEX');
                            if (!$isIndex) {
                                $afterIdx = $getNextSignificantIndex($scanIdx);
                                if ($afterIdx !== null && $tokens[$afterIdx]['type'] === 'word' && strtoupper($tokens[$afterIdx]['value']) === 'INDEX') {
                                    $isIndex = true;
                                }
                            }
                            if ($isIndex) {
                                $pendingIndexOn = true;
                                $inRenameTable = false;
                                $inLockTables = false;
                                continue;
                            }
                        }
                    }
                } elseif ($upper === 'INSERT' || $upper === 'REPLACE') {
                    $expectTable = true;
                    $allowCommaTableList = false;
                    $inRenameTable = false;
                    $inLockTables = false;
                    continue;
                } elseif ($upper === 'ALTER') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'TABLE' || $nextUpper === 'IGNORE') {
                            $expectTable = true;
                            $allowCommaTableList = false;
                            $inRenameTable = false;
                            $inLockTables = false;
                            continue;
                        }
                    }
                } elseif ($upper === 'TRUNCATE') {
                    $expectTable = true;
                    $allowCommaTableList = false;
                    $inRenameTable = false;
                    $inLockTables = false;
                    continue;
                } elseif ($upper === 'RENAME') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word' && strtoupper($tokens[$nextIdx]['value']) === 'TABLE') {
                        $expectTable = true;
                        $allowCommaTableList = false;
                        $inRenameTable = true;
                        $renameExpectTo = false;
                        $inLockTables = false;
                        continue;
                    }
                } elseif ($upper === 'LOCK') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'TABLES' || $nextUpper === 'TABLE') {
                            $expectTable = true;
                            $allowCommaTableList = false;
                            $inLockTables = true;
                            $lockExpectAliasOrComma = false;
                            continue;
                        }
                    }
                } elseif ($upper === 'UPDATE') {
                    $prev = $getPrevSignificant($i);
                    // 排除 ON DUPLICATE KEY UPDATE / FOR UPDATE
                    if ($prev === null || ($prev['type'] !== 'word' || !in_array(strtoupper($prev['value']), ['KEY', 'FOR'], true))) {
                        $expectTable = true;
                        $allowCommaTableList = true;
                        $inRenameTable = false;
                        $inLockTables = false;
                        continue;
                    }
                } elseif ($upper === 'FROM') {
                    $prev = $getPrevSignificant($i);
                    // 排除 SUBSTRING(... FROM ...) / TRIM(... FROM ...) 等，简单判断若紧跟在函数参数括号内则不视为表列表？这里仅跳过前面明确为 EXTRACT/TRIM/SUBSTRING 情况
                    if ($prev === null || ($prev['type'] !== 'word' || !in_array(strtoupper($prev['value']), ['EXTRACT'], true))) {
                        $expectTable = true;
                        $allowCommaTableList = true;
                        $inRenameTable = false;
                        $inLockTables = false;
                        continue;
                    }
                } elseif ($upper === 'JOIN' || $upper === 'STRAIGHT_JOIN' || $upper === 'REFERENCES' || $upper === 'LIKE') {
                    $expectTable = true;
                    $allowCommaTableList = false;
                    continue;
                } elseif (($upper === 'DESCRIBE' || $upper === 'DESC' || $upper === 'EXPLAIN') && $getPrevSignificant($i) === null) {
                    $expectTable = true;
                    $allowCommaTableList = false;
                    continue;
                }

                continue;
            }

            if ($tok['type'] === 'backtick') {
                if ($expectTable) {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'punct' && $tokens[$nextIdx]['value'] === '.') {
                        continue;
                    }
                    $newToken = self::replacePrefixInIdentifier($tok['value'], $tablePrefix);
                    if ($newToken !== $tok['value']) {
                        $replacements[$i] = $newToken;
                    }
                    $expectTable = false;
                    if ($inRenameTable) {
                        $renameExpectTo = true;
                    } elseif ($inLockTables) {
                        $lockExpectAliasOrComma = true;
                    }
                }
                continue;
            }

            if ($tok['type'] === 'punct') {
                $val = $tok['value'];
                if ($val === '.') {
                    // db.table 点号后保持 expectTable 以便替换表名
                    $prev = $getPrevSignificant($i);
                    if ($prev !== null && ($prev['type'] === 'word' || $prev['type'] === 'backtick')) {
                        $nextIdx = $getNextSignificantIndex($i);
                        if ($nextIdx !== null && ($tokens[$nextIdx]['type'] === 'word' || $tokens[$nextIdx]['type'] === 'backtick')) {
                            if ($expectTable) {
                                continue;
                            }
                        }
                    }
                } elseif ($val === ',') {
                    if ($inRenameTable && $renameExpectTo) {
                        $renameExpectTo = false;
                        $expectTable = true;
                    } elseif ($inLockTables && $lockExpectAliasOrComma) {
                        $lockExpectAliasOrComma = false;
                        $expectTable = true;
                    } elseif ($allowCommaTableList) {
                        $expectTable = true;
                    }
                } elseif ($val === '(' || $val === ')') {
                    // 如 CREATE TABLE t (LIKE cms_other) 会在括号内由 LIKE 重新触发
                    // 如 INSERT INTO t (col1, col2) 或 CREATE TABLE t (id int) 则结束逗号表列表
                    if ($val === '(') {
                        $allowCommaTableList = false;
                    }
                }
            }
        }

        if (empty($replacements)) {
            return $sql;
        }

        $result = '';
        for ($i = 0; $i < $count; $i++) {
            $result .= $replacements[$i] ?? $tokens[$i]['value'];
        }
        return $result;
    }

    /**
     * 替换单个标识符（反引号包裹或裸表名）开头的 cms_ 前缀
     *
     * @param string $identifier  原始标识符 token
     * @param string $tablePrefix 目标表前缀
     * @return string
     */
    protected static function replacePrefixInIdentifier(string $identifier, string $tablePrefix): string
    {
        if (strlen($identifier) >= 2 && $identifier[0] === '`' && $identifier[strlen($identifier) - 1] === '`') {
            $inner = substr($identifier, 1, -1);
            if (strpos($inner, 'cms_') === 0) {
                return '`' . $tablePrefix . substr($inner, 4) . '`';
            }
            return $identifier;
        }

        if (strpos($identifier, 'cms_') === 0) {
            return $tablePrefix . substr($identifier, 4);
        }

        return $identifier;
    }

    /**
     * 将单条 SQL 拆分为保留原文的词法 token 列表
     *
     * @param string $sql SQL 语句
     * @return array<int, array{type: string, value: string}>
     */
    protected static function tokenize(string $sql): array
    {
        $tokens = [];
        $len = strlen($sql);
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            // 空白字符
            if (ctype_space($ch)) {
                $start = $i;
                while ($i < $len && ctype_space($sql[$i])) {
                    $i++;
                }
                $tokens[] = ['type' => 'ws', 'value' => substr($sql, $start, $i - $start)];
                continue;
            }

            // 条件注释 /*! ... */（原样保留但标记为 comment 或拆出？保留为 comment，避免污染引号）
            if ($ch === '/' && $next === '*') {
                $start = $i;
                $i += 2;
                while ($i < $len) {
                    if ($sql[$i] === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                        $i += 2;
                        break;
                    }
                    $i++;
                }
                $tokens[] = ['type' => 'comment', 'value' => substr($sql, $start, $i - $start)];
                continue;
            }

            // 单引号字符串
            if ($ch === "'") {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === '\\' && $i + 1 < $len) {
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $tokens[] = ['type' => 'string', 'value' => substr($sql, $start, $i - $start)];
                continue;
            }

            // 双引号字符串
            if ($ch === '"') {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === '\\' && $i + 1 < $len) {
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === '"') {
                        if ($i + 1 < $len && $sql[$i + 1] === '"') {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $tokens[] = ['type' => 'string', 'value' => substr($sql, $start, $i - $start)];
                continue;
            }

            // 反引号标识符
            if ($ch === '`') {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === '`') {
                        if ($i + 1 < $len && $sql[$i + 1] === '`') {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $tokens[] = ['type' => 'backtick', 'value' => substr($sql, $start, $i - $start)];
                continue;
            }

            // 单词/标识符
            if (ctype_alpha($ch) || $ch === '_' || $ch === '$') {
                $start = $i;
                while ($i < $len && (ctype_alnum($sql[$i]) || $sql[$i] === '_' || $sql[$i] === '$')) {
                    $i++;
                }
                $tokens[] = ['type' => 'word', 'value' => substr($sql, $start, $i - $start)];
                continue;
            }

            $tokens[] = ['type' => 'punct', 'value' => $ch];
            $i++;
        }

        return $tokens;
    }

    /**
     * 转义 LIKE 查询中的通配符（\、%、_），防止通配符注入枚举
     *
     * @param string $value 原始检索字符串
     * @return string
     */
    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
