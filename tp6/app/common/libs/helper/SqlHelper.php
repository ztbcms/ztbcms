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

            // normal 状态：统一换行符而不影响字符串字面量内部原始换行
            if ($ch === "\r") {
                $current .= "\n";
                $i += ($next === "\n") ? 2 : 1;
                continue;
            }

            // normal 状态：处理注释
            if ($ch === '#') {
                while ($i < $length && $sql[$i] !== "\n" && $sql[$i] !== "\r") {
                    $i++;
                }
                if ($i < $length) {
                    $current .= "\n";
                    $i += ($sql[$i] === "\r" && $i + 1 < $length && $sql[$i + 1] === "\n") ? 2 : 1;
                }
                continue;
            }

            if ($ch === '-' && $next === '-') {
                $after = ($i + 2 < $length) ? $sql[$i + 2] : '';
                if ($after === '' || ctype_space($after)) {
                    while ($i < $length && $sql[$i] !== "\n" && $sql[$i] !== "\r") {
                        $i++;
                    }
                    if ($i < $length) {
                        $current .= "\n";
                        $i += ($sql[$i] === "\r" && $i + 1 < $length && $sql[$i + 1] === "\n") ? 2 : 1;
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
     * 基于词法 Token 扫描，全量替换 SQL 语句中表名位置及未使用别名的表限定符中的 cms_ 前缀，
     * 避免误替换字段名、函数参数、字符串字面量、注释或索引名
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
        $queryScopes = [
            0 => [
                'parent' => null,
                'unaliased' => [],
                'sameNameAliased' => [],
            ],
        ];
        $nextQueryId = 1;
        $hasAnyUnaliased = false;
        $tokenQueryIds = [];
        $schemaTokenIndices = [];     // 第一遍识别出的 schema token 索引（避免第二遍误替换库名）

        $skipKeywords = [
            'TEMPORARY', 'IF', 'NOT', 'EXISTS', 'IGNORE',
            'LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'QUICK',
        ];
        $tableListEndKeywords = [
            'WHERE', 'SET', 'VALUES', 'VALUE', 'SELECT', 'GROUP', 'ORDER',
            'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'INTERSECT', 'EXCEPT', 'FOR', 'INTO', 'PARTITION', 'LOCK',
            'INDEX', 'KEY', 'PRIMARY', 'UNIQUE', 'FULLTEXT', 'SPATIAL', 'CONSTRAINT',
            'RETURNING', 'WINDOW',
        ];
        $nonTableFromFunctions = ['EXTRACT', 'TRIM', 'SUBSTRING', 'SUBSTR', 'POSITION', 'OVERLAY'];
        $aliasStopKeywords = [
            'WHERE', 'SET', 'VALUES', 'VALUE', 'SELECT', 'JOIN', 'INNER', 'LEFT', 'RIGHT',
            'CROSS', 'NATURAL', 'OUTER', 'STRAIGHT_JOIN', 'ON', 'USING', 'GROUP', 'ORDER',
            'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'INTERSECT', 'EXCEPT', 'FOR', 'INTO', 'PARTITION', 'LOCK',
            'INDEX', 'KEY', 'PRIMARY', 'UNIQUE', 'FULLTEXT', 'SPATIAL', 'CONSTRAINT',
            'TO', 'AS', 'RENAME', 'ADD', 'DROP', 'MODIFY', 'CHANGE', 'ALTER', 'ENGINE',
            'COMMENT', 'DEFAULT', 'COLLATE', 'CHARACTER', 'CHARSET', 'AUTO_INCREMENT',
            'READ', 'WRITE', 'LOW_PRIORITY', 'LOCAL', 'WINDOW', 'RETURNING',
        ];

        $getPrevSignificantIndex = function (int $idx) use ($tokens): ?int {
            for ($k = $idx - 1; $k >= 0; $k--) {
                if ($tokens[$k]['type'] !== 'ws' && $tokens[$k]['type'] !== 'comment') {
                    return $k;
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

        $isFollowedByParen = function (int $idx) use ($tokens, $getNextSignificantIndex): bool {
            $nextIdx = $getNextSignificantIndex($idx);
            return $nextIdx !== null && $tokens[$nextIdx]['type'] === 'punct' && $tokens[$nextIdx]['value'] === '(';
        };

        $isQualifiedPrefix = function (int $idx) use ($tokens, $getNextSignificantIndex): bool {
            $nextIdx = $getNextSignificantIndex($idx);
            return $nextIdx !== null && $tokens[$nextIdx]['type'] === 'punct' && $tokens[$nextIdx]['value'] === '.';
        };

        $stripBackticks = function (string $value): string {
            if (strlen($value) >= 2 && $value[0] === '`' && $value[strlen($value) - 1] === '`') {
                return substr($value, 1, -1);
            }
            return $value;
        };

        // 按括号层级维护作用域，避免 JOIN 或子查询括号污染外层 FROM 逗号表列表或函数内 FROM
        $scopeStack = [[
            'kind' => 'root', // root | func | subquery | paren
            'queryId' => 0,
            'isDerivedTable' => false,
            'inTableList' => false,
            'funcName' => '',
            'inCreateTableLike' => false,
            'inAlterTable' => false,
            'alterExpectRenameTarget' => false,
            'inRenameTable' => false,
            'renameExpectTo' => false,
            'inLockTables' => false,
            'lockExpectComma' => false,
            'pendingIndexOn' => false,
        ]];

        $expectTable = false;
        $lastReplacedTableRaw = null;
        $lastReplacedTableQueryId = null;
        $expectTableAliasCheck = false;
        $expectDerivedTableAlias = false;
        $sawCreateTableHeader = false;
        $waitingCreateTableOpenParen = false;
        $expectCreateTableLike = false;

        $markLastTableUnaliased = function () use (&$lastReplacedTableRaw, &$lastReplacedTableQueryId, &$queryScopes, &$hasAnyUnaliased, &$expectTableAliasCheck): void {
            if ($expectTableAliasCheck && $lastReplacedTableRaw !== null && $lastReplacedTableQueryId !== null) {
                $queryScopes[$lastReplacedTableQueryId]['unaliased'][$lastReplacedTableRaw] = true;
                $hasAnyUnaliased = true;
            }
            $expectTableAliasCheck = false;
        };

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok['type'] === 'ws' || $tok['type'] === 'comment') {
                continue;
            }

            $top = count($scopeStack) - 1;

            if ($tok['type'] === 'word') {
                $tokenQueryIds[$i] = $scopeStack[$top]['queryId'];
                $upper = strtoupper($tok['value']);

                // 处理派生表后的显式别名，避免子查询/派生表同名别名被外层未别名表规则误替换
                if ($expectDerivedTableAlias) {
                    $curQid = $scopeStack[$top]['queryId'];
                    if ($upper === 'AS') {
                        $aliasIdx = $getNextSignificantIndex($i);
                        if ($aliasIdx !== null && ($tokens[$aliasIdx]['type'] === 'word' || $tokens[$aliasIdx]['type'] === 'backtick')) {
                            $aliasRaw = strtolower($stripBackticks($tokens[$aliasIdx]['value']));
                            $queryScopes[$curQid]['sameNameAliased'][$aliasRaw] = true;
                        }
                        $expectDerivedTableAlias = false;
                        continue;
                    }
                    if (!in_array($upper, $aliasStopKeywords, true)) {
                        $aliasRaw = strtolower($tok['value']);
                        $queryScopes[$curQid]['sameNameAliased'][$aliasRaw] = true;
                        $expectDerivedTableAlias = false;
                        continue;
                    }
                    $expectDerivedTableAlias = false;
                }

                // 处理待匹配 INDEX ... ON <table>
                if ($scopeStack[$top]['pendingIndexOn']) {
                    if ($upper === 'ON') {
                        $scopeStack[$top]['pendingIndexOn'] = false;
                        $expectTable = true;
                        continue;
                    }
                    continue;
                }

                // 处理 RENAME TABLE a TO b, c TO d
                if ($scopeStack[$top]['inRenameTable'] && $scopeStack[$top]['renameExpectTo']) {
                    if ($upper === 'TO') {
                        $scopeStack[$top]['renameExpectTo'] = false;
                        $expectTable = true;
                        continue;
                    }
                }

                // 处理 ALTER TABLE ... RENAME [TO|AS] <new_table>
                if ($scopeStack[$top]['alterExpectRenameTarget']) {
                    if ($upper === 'TO' || $upper === 'AS') {
                        $scopeStack[$top]['alterExpectRenameTarget'] = false;
                        $expectTable = true;
                        continue;
                    }
                    if ($upper === 'COLUMN' || $upper === 'INDEX' || $upper === 'KEY') {
                        $scopeStack[$top]['alterExpectRenameTarget'] = false;
                        continue;
                    }
                    // 直接跟新表名：ALTER TABLE cms_a RENAME cms_b
                    $scopeStack[$top]['alterExpectRenameTarget'] = false;
                    $expectTable = true;
                }

                // 消费表名 token
                if ($expectTable) {
                    if (in_array($upper, $skipKeywords, true)) {
                        continue;
                    }
                    if ($upper === 'TABLE' || $upper === 'TABLES' || $upper === 'INTO' || $upper === 'FROM') {
                        continue;
                    }
                    if ($upper === 'SELECT' || $upper === 'SET') {
                        $expectTable = false;
                        $scopeStack[$top]['inTableList'] = false;
                        continue;
                    }
                    // db.table：当前 token 是库名，不替换，记录索引并保持 expectTable
                    if ($isQualifiedPrefix($i)) {
                        $schemaTokenIndices[$i] = true;
                        continue;
                    }

                    $rawIdent = $tok['value'];
                    $newToken = self::replacePrefixInIdentifier($rawIdent, $tablePrefix);
                    if ($newToken !== $rawIdent) {
                        $replacements[$i] = $newToken;
                        $lastReplacedTableRaw = strtolower($rawIdent);
                        $lastReplacedTableQueryId = $scopeStack[$top]['queryId'];
                        $expectTableAliasCheck = true;
                    } else {
                        $lastReplacedTableRaw = null;
                        $lastReplacedTableQueryId = null;
                        $expectTableAliasCheck = false;
                    }

                    $expectTable = false;
                    if ($scopeStack[$top]['inRenameTable']) {
                        $scopeStack[$top]['renameExpectTo'] = true;
                    } elseif ($scopeStack[$top]['inLockTables']) {
                        $scopeStack[$top]['lockExpectComma'] = true;
                    } elseif ($sawCreateTableHeader) {
                        $waitingCreateTableOpenParen = true;
                        $sawCreateTableHeader = false;
                    } elseif ($expectCreateTableLike) {
                        $expectCreateTableLike = false;
                    }
                    continue;
                }

                // 检查刚替换的表名后是否立即声明了显式别名（AS alias 或 alias）
                if ($expectTableAliasCheck && $lastReplacedTableRaw !== null) {
                    $tableQid = $lastReplacedTableQueryId ?? $scopeStack[$top]['queryId'];
                    if ($upper === 'AS') {
                        $aliasIdx = $getNextSignificantIndex($i);
                        if ($aliasIdx !== null && ($tokens[$aliasIdx]['type'] === 'word' || $tokens[$aliasIdx]['type'] === 'backtick')) {
                            $aliasRaw = strtolower($stripBackticks($tokens[$aliasIdx]['value']));
                            if ($aliasRaw === $lastReplacedTableRaw) {
                                $queryScopes[$tableQid]['sameNameAliased'][$lastReplacedTableRaw] = true;
                            }
                        } else {
                            $queryScopes[$tableQid]['unaliased'][$lastReplacedTableRaw] = true;
                            $hasAnyUnaliased = true;
                        }
                        $expectTableAliasCheck = false;
                    } elseif (!in_array($upper, $aliasStopKeywords, true)) {
                        $aliasRaw = strtolower($tok['value']);
                        if ($aliasRaw === $lastReplacedTableRaw) {
                            $queryScopes[$tableQid]['sameNameAliased'][$lastReplacedTableRaw] = true;
                        }
                        $expectTableAliasCheck = false;
                    } else {
                        $queryScopes[$tableQid]['unaliased'][$lastReplacedTableRaw] = true;
                        $hasAnyUnaliased = true;
                        $expectTableAliasCheck = false;
                    }
                }

                // 集合操作（UNION / INTERSECT / EXCEPT）各分支使用独立兄弟查询作用域，互不干扰别名判定
                if (in_array($upper, ['UNION', 'INTERSECT', 'EXCEPT'], true) && !$isQualifiedPrefix($i)) {
                    $curQid = $scopeStack[$top]['queryId'];
                    $newQueryId = $nextQueryId++;
                    $queryScopes[$newQueryId] = [
                        'parent' => $queryScopes[$curQid]['parent'],
                        'unaliased' => [],
                        'sameNameAliased' => [],
                    ];
                    $scopeStack[$top]['queryId'] = $newQueryId;
                    $scopeStack[$top]['inTableList'] = false;
                    continue;
                }

                // 进入 CREATE TABLE ... AS / SELECT 时立即结束 LIKE 建表候选状态
                if ($waitingCreateTableOpenParen && ($upper === 'AS' || $upper === 'SELECT' || $upper === 'IGNORE' || $upper === 'REPLACE')) {
                    $waitingCreateTableOpenParen = false;
                }

                // CREATE TABLE ... ( ... LIKE cms_other ) 或 CREATE TABLE cms_a LIKE cms_b
                if ($upper === 'LIKE') {
                    if ($waitingCreateTableOpenParen || $scopeStack[$top]['inCreateTableLike']) {
                        $expectTable = true;
                        $expectCreateTableLike = true;
                        $waitingCreateTableOpenParen = false;
                        continue;
                    }
                    // 普通 WHERE col LIKE pattern 绝不进入 expectTable
                    continue;
                }

                // 识别 ALTER TABLE ... RENAME [TO|AS] <table>
                if ($scopeStack[$top]['inAlterTable'] && $upper === 'RENAME') {
                    $scopeStack[$top]['alterExpectRenameTarget'] = true;
                    continue;
                }

                if ($scopeStack[$top]['inTableList'] && in_array($upper, $tableListEndKeywords, true)) {
                    $scopeStack[$top]['inTableList'] = false;
                }

                // 识别引导表名的关键字上下文
                if ($upper === 'DROP') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'INDEX') {
                            $scopeStack[$top]['pendingIndexOn'] = true;
                            $scopeStack[$top]['inRenameTable'] = false;
                            $scopeStack[$top]['inLockTables'] = false;
                            continue;
                        }
                        if ($nextUpper === 'TABLE' || $nextUpper === 'TEMPORARY') {
                            $expectTable = true;
                            $scopeStack[$top]['inTableList'] = true;
                            $scopeStack[$top]['inRenameTable'] = false;
                            $scopeStack[$top]['inLockTables'] = false;
                            continue;
                        }
                    }
                } elseif ($upper === 'CREATE') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'TABLE' || $nextUpper === 'TEMPORARY') {
                            $expectTable = true;
                            $sawCreateTableHeader = true;
                            $scopeStack[$top]['inTableList'] = false;
                            $scopeStack[$top]['inRenameTable'] = false;
                            $scopeStack[$top]['inLockTables'] = false;
                            continue;
                        }
                        if (in_array($nextUpper, ['INDEX', 'UNIQUE', 'FULLTEXT', 'SPATIAL'], true)) {
                            $isIndex = ($nextUpper === 'INDEX');
                            if (!$isIndex) {
                                $afterIdx = $getNextSignificantIndex($nextIdx);
                                if ($afterIdx !== null && $tokens[$afterIdx]['type'] === 'word' && strtoupper($tokens[$afterIdx]['value']) === 'INDEX') {
                                    $isIndex = true;
                                }
                            }
                            if ($isIndex) {
                                $scopeStack[$top]['pendingIndexOn'] = true;
                                $scopeStack[$top]['inRenameTable'] = false;
                                $scopeStack[$top]['inLockTables'] = false;
                                continue;
                            }
                        }
                    }
                } elseif ($upper === 'INSERT') {
                    // 避免误匹配函数或列引用
                    if (!$isFollowedByParen($i) && !$isQualifiedPrefix($i)) {
                        $expectTable = true;
                        $scopeStack[$top]['inTableList'] = false;
                        $scopeStack[$top]['inRenameTable'] = false;
                        $scopeStack[$top]['inLockTables'] = false;
                        continue;
                    }
                } elseif ($upper === 'REPLACE') {
                    // 区分 REPLACE INTO / REPLACE [LOW_PRIORITY|DELAYED] table（含反引号表名）与字符串函数 REPLACE(a, b, c)
                    $nextIdx = $getNextSignificantIndex($i);
                    if (
                        !$isFollowedByParen($i)
                        && !$isQualifiedPrefix($i)
                        && $nextIdx !== null
                        && ($tokens[$nextIdx]['type'] === 'word' || $tokens[$nextIdx]['type'] === 'backtick')
                    ) {
                        $expectTable = true;
                        $scopeStack[$top]['inTableList'] = false;
                        $scopeStack[$top]['inRenameTable'] = false;
                        $scopeStack[$top]['inLockTables'] = false;
                        continue;
                    }
                } elseif ($upper === 'ALTER') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'TABLE' || $nextUpper === 'IGNORE') {
                            $expectTable = true;
                            $scopeStack[$top]['inAlterTable'] = true;
                            $scopeStack[$top]['alterExpectRenameTarget'] = false;
                            $scopeStack[$top]['inTableList'] = false;
                            $scopeStack[$top]['inRenameTable'] = false;
                            $scopeStack[$top]['inLockTables'] = false;
                            continue;
                        }
                    }
                } elseif ($upper === 'TRUNCATE') {
                    // 区分 TRUNCATE [TABLE] tbl 与数值函数 TRUNCATE(x, d)
                    if (!$isFollowedByParen($i) && !$isQualifiedPrefix($i)) {
                        $expectTable = true;
                        $scopeStack[$top]['inTableList'] = false;
                        $scopeStack[$top]['inRenameTable'] = false;
                        $scopeStack[$top]['inLockTables'] = false;
                        continue;
                    }
                } elseif ($upper === 'RENAME') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word' && strtoupper($tokens[$nextIdx]['value']) === 'TABLE') {
                        $expectTable = true;
                        $scopeStack[$top]['inTableList'] = false;
                        $scopeStack[$top]['inRenameTable'] = true;
                        $scopeStack[$top]['renameExpectTo'] = false;
                        $scopeStack[$top]['inLockTables'] = false;
                        continue;
                    }
                } elseif ($upper === 'LOCK') {
                    $nextIdx = $getNextSignificantIndex($i);
                    if ($nextIdx !== null && $tokens[$nextIdx]['type'] === 'word') {
                        $nextUpper = strtoupper($tokens[$nextIdx]['value']);
                        if ($nextUpper === 'TABLES' || $nextUpper === 'TABLE') {
                            $expectTable = true;
                            $scopeStack[$top]['inTableList'] = false;
                            $scopeStack[$top]['inLockTables'] = true;
                            $scopeStack[$top]['lockExpectComma'] = false;
                            continue;
                        }
                    }
                } elseif ($upper === 'UPDATE') {
                    $prevIdx = $getPrevSignificantIndex($i);
                    $prev = $prevIdx !== null ? $tokens[$prevIdx] : null;
                    if (
                        !$isFollowedByParen($i)
                        && !$isQualifiedPrefix($i)
                        && ($prev === null || $prev['type'] !== 'word' || !in_array(strtoupper($prev['value']), ['KEY', 'FOR'], true))
                    ) {
                        $expectTable = true;
                        $scopeStack[$top]['inTableList'] = true;
                        $scopeStack[$top]['inRenameTable'] = false;
                        $scopeStack[$top]['inLockTables'] = false;
                        continue;
                    }
                } elseif ($upper === 'FROM') {
                    // 函数括号内部（如 EXTRACT(YEAR FROM col)、TRIM('x' FROM col)、SUBSTRING(s FROM 1)）不视为表名上下文
                    $inNonTableFunc = ($scopeStack[$top]['kind'] === 'func' && in_array($scopeStack[$top]['funcName'], $nonTableFromFunctions, true));
                    if (!$inNonTableFunc && !$isQualifiedPrefix($i)) {
                        $expectTable = true;
                        $scopeStack[$top]['inTableList'] = true;
                        $scopeStack[$top]['inRenameTable'] = false;
                        $scopeStack[$top]['inLockTables'] = false;
                        continue;
                    }
                } elseif ($upper === 'JOIN' || $upper === 'STRAIGHT_JOIN') {
                    $expectTable = true;
                    // 保留当前作用域的 inTableList，确保 FROM cms_a JOIN cms_b ON 1=1, cms_c 中的 cms_c 仍被替换
                    continue;
                } elseif ($upper === 'REFERENCES') {
                    $expectTable = true;
                    continue;
                } elseif (($upper === 'DESCRIBE' || $upper === 'DESC' || $upper === 'EXPLAIN') && $getPrevSignificantIndex($i) === null) {
                    $expectTable = true;
                    continue;
                }

                continue;
            }

            if ($tok['type'] === 'backtick') {
                $tokenQueryIds[$i] = $scopeStack[$top]['queryId'];

                // 处理派生表后的反引号显式别名
                if ($expectDerivedTableAlias) {
                    $curQid = $scopeStack[$top]['queryId'];
                    $aliasRaw = strtolower($stripBackticks($tok['value']));
                    $queryScopes[$curQid]['sameNameAliased'][$aliasRaw] = true;
                    $expectDerivedTableAlias = false;
                    continue;
                }

                // 处理 ALTER TABLE `cms_a` RENAME `cms_b`（省略 TO/AS 直接跟反引号表名）
                if ($scopeStack[$top]['alterExpectRenameTarget']) {
                    $scopeStack[$top]['alterExpectRenameTarget'] = false;
                    $expectTable = true;
                }

                if ($expectTable) {
                    if ($isQualifiedPrefix($i)) {
                        $schemaTokenIndices[$i] = true;
                        continue;
                    }
                    $rawIdent = $stripBackticks($tok['value']);
                    $newToken = self::replacePrefixInIdentifier($tok['value'], $tablePrefix);
                    if ($newToken !== $tok['value']) {
                        $replacements[$i] = $newToken;
                        $lastReplacedTableRaw = strtolower($rawIdent);
                        $lastReplacedTableQueryId = $scopeStack[$top]['queryId'];
                        $expectTableAliasCheck = true;
                    } else {
                        $lastReplacedTableRaw = null;
                        $lastReplacedTableQueryId = null;
                        $expectTableAliasCheck = false;
                    }

                    $expectTable = false;
                    if ($scopeStack[$top]['inRenameTable']) {
                        $scopeStack[$top]['renameExpectTo'] = true;
                    } elseif ($scopeStack[$top]['inLockTables']) {
                        $scopeStack[$top]['lockExpectComma'] = true;
                    } elseif ($sawCreateTableHeader) {
                        $waitingCreateTableOpenParen = true;
                        $sawCreateTableHeader = false;
                    } elseif ($expectCreateTableLike) {
                        $expectCreateTableLike = false;
                    }
                } elseif ($expectTableAliasCheck && $lastReplacedTableRaw !== null) {
                    $tableQid = $lastReplacedTableQueryId ?? $scopeStack[$top]['queryId'];
                    $aliasRaw = strtolower($stripBackticks($tok['value']));
                    if ($aliasRaw === $lastReplacedTableRaw) {
                        $queryScopes[$tableQid]['sameNameAliased'][$lastReplacedTableRaw] = true;
                    }
                    $expectTableAliasCheck = false;
                }
                continue;
            }

            if ($tok['type'] === 'punct') {
                $expectDerivedTableAlias = false;
                $val = $tok['value'];
                if ($val === '.') {
                    $prevIdx = $getPrevSignificantIndex($i);
                    $nextIdx = $getNextSignificantIndex($i);
                    if (
                        $expectTable
                        && $prevIdx !== null
                        && ($tokens[$prevIdx]['type'] === 'word' || $tokens[$prevIdx]['type'] === 'backtick')
                        && $nextIdx !== null
                        && ($tokens[$nextIdx]['type'] === 'word' || $tokens[$nextIdx]['type'] === 'backtick')
                    ) {
                        // db.table 点号后保持 expectTable 以便替换真实表名
                        continue;
                    }
                } elseif ($val === ',') {
                    $markLastTableUnaliased();
                    if ($scopeStack[$top]['inRenameTable'] && $scopeStack[$top]['renameExpectTo']) {
                        $scopeStack[$top]['renameExpectTo'] = false;
                        $expectTable = true;
                    } elseif ($scopeStack[$top]['inLockTables'] && $scopeStack[$top]['lockExpectComma']) {
                        $scopeStack[$top]['lockExpectComma'] = false;
                        $expectTable = true;
                    } elseif ($scopeStack[$top]['inTableList']) {
                        $expectTable = true;
                    }
                } elseif ($val === '(') {
                    $markLastTableUnaliased();
                    $prevIdx = $getPrevSignificantIndex($i);
                    $nextIdx = $getNextSignificantIndex($i);
                    $isSubquery = (
                        $nextIdx !== null
                        && $tokens[$nextIdx]['type'] === 'word'
                        && in_array(strtoupper($tokens[$nextIdx]['value']), ['SELECT', 'WITH'], true)
                    );
                    $isFunc = (!$isSubquery && $prevIdx !== null && $tokens[$prevIdx]['type'] === 'word');
                    $funcName = $isFunc ? strtoupper($tokens[$prevIdx]['value']) : '';
                    // 仅 CREATE TABLE t (LIKE ...) 的括号视为建表 LIKE 作用域，避免括号包裹 CTAS 查询误替换 WHERE LIKE 字段
                    $inCreateLike = (
                        $waitingCreateTableOpenParen
                        && $nextIdx !== null
                        && $tokens[$nextIdx]['type'] === 'word'
                        && strtoupper($tokens[$nextIdx]['value']) === 'LIKE'
                    );
                    $waitingCreateTableOpenParen = false;

                    $parentQueryId = $scopeStack[$top]['queryId'];
                    $childQueryId = $parentQueryId;
                    if ($isSubquery) {
                        $childQueryId = $nextQueryId++;
                        $queryScopes[$childQueryId] = [
                            'parent' => $parentQueryId,
                            'unaliased' => [],
                            'sameNameAliased' => [],
                        ];
                    }
                    $isDerivedTable = ($expectTable && $isSubquery);

                    $scopeStack[] = [
                        'kind' => $isSubquery ? 'subquery' : ($isFunc ? 'func' : 'paren'),
                        'queryId' => $childQueryId,
                        'isDerivedTable' => $isDerivedTable,
                        'inTableList' => false,
                        'funcName' => $funcName,
                        'inCreateTableLike' => $inCreateLike,
                        'inAlterTable' => false,
                        'alterExpectRenameTarget' => false,
                        'inRenameTable' => false,
                        'renameExpectTo' => false,
                        'inLockTables' => false,
                        'lockExpectComma' => false,
                        'pendingIndexOn' => false,
                    ];
                    // 如 FROM (SELECT ...) 则当前 '(' 结束本次 expectTable，交由子查询内部处理
                    if ($expectTable && $isSubquery) {
                        $expectTable = false;
                    }
                } elseif ($val === ')') {
                    $markLastTableUnaliased();
                    if (count($scopeStack) > 1) {
                        $popped = array_pop($scopeStack);
                        if (!empty($popped['isDerivedTable'])) {
                            $expectDerivedTableAlias = true;
                        }
                    }
                }
            }
        }
        $markLastTableUnaliased();

        // 第二遍：按查询作用域链同步替换对已替换且未声明同名别名的表限定引用（如 cms_a.id -> ztb_a.id），排除 schema token 与显式别名
        if ($hasAnyUnaliased) {
            $resolveShouldReplaceQualifier = function (int $queryId, string $raw) use (&$queryScopes): bool {
                $cur = $queryId;
                while ($cur !== null) {
                    $scope = $queryScopes[$cur];
                    if (isset($scope['sameNameAliased'][$raw])) {
                        return false;
                    }
                    if (isset($scope['unaliased'][$raw])) {
                        return true;
                    }
                    $cur = $scope['parent'];
                }
                return false;
            };

            for ($i = 0; $i < $count; $i++) {
                if (isset($replacements[$i]) || isset($schemaTokenIndices[$i])) {
                    continue;
                }
                $tok = $tokens[$i];
                if ($tok['type'] !== 'word' && $tok['type'] !== 'backtick') {
                    continue;
                }
                // 必须是限定前缀 `ident`.`col` / `ident`.col / ident.col
                if (!$isQualifiedPrefix($i)) {
                    continue;
                }
                // 排除三段式 `schema`.`table`.`col` 中的 schema 段：若后方已经是 .tbl.col 则当前为库名，跳过
                $dotIdx = $getNextSignificantIndex($i);
                $afterDotIdx = $dotIdx !== null ? $getNextSignificantIndex($dotIdx) : null;
                if ($afterDotIdx !== null && $isQualifiedPrefix($afterDotIdx)) {
                    continue;
                }

                $raw = strtolower($stripBackticks($tok['value']));
                $queryId = $tokenQueryIds[$i] ?? 0;
                if (!$resolveShouldReplaceQualifier($queryId, $raw)) {
                    continue;
                }

                $newToken = self::replacePrefixInIdentifier($tok['value'], $tablePrefix);
                if ($newToken !== $tok['value']) {
                    $replacements[$i] = $newToken;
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

            // 块注释 / 条件注释 /* ... */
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
