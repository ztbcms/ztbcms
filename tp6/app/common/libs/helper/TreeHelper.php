<?php
/**
 * Author: jayinton
 */

namespace app\common\libs\helper;

/**
 * 树状结构工具类
 * Class TreeHelper
 *
 * @package app\common\libs\helper
 */
class TreeHelper
{
    /**
     * 根据给定的散列数组结构，整理成树状结构
     *
     * 格式如：（用children来做层级区分）
     * {
          id:1,
     *    level: 0
     *    children:[ {id:2, level:1, children: []}, {id:3, level:1, children: []} ]
     *  }
     *
     * @param  array  $array  待处理数组
     * @param  int|string  $pid  父节点ID
     * @param  array  $config  配置
     * @param  int  $level
     *
     * @return array 散列数组
     */
    static function arrayToTree(array $array, $pid, $config = [], $level = 0)
    {
        $curConfig = [
            'idKey'       => isset($config['idKey']) ? $config['idKey'] : 'id',// 节点的ID字段名
            'parentKey'   => isset($config['parentKey']) ? $config['parentKey'] : 'pid', // 父节点的ID字段名
            'childrenKey' => isset($config['childrenKey']) ? $config['childrenKey'] : 'children', // 子列表的key名
            'maxLevel'    => isset($config['maxLevel']) ? $config['maxLevel'] : 0,// 最大层级，0为不限制。父节点算一层
            'levelKey'    => isset($config['levelKey']) ? $config['levelKey'] : 'level',// 层级的key名，按从0开始
        ];
        $childrenByParent = null;
        if (self::isIntegerTreeId($pid)) {
            $childrenByParent = [];
            foreach ($array as $item) {
                $parent = $item[$curConfig['parentKey']] ?? null;
                $id = $item[$curConfig['idKey']] ?? null;
                if (!self::isIntegerTreeId($parent) || !self::isIntegerTreeId($id)) {
                    // 原有调用可能传入其他类型，保留宽松比较的匹配行为。
                    $childrenByParent = null;
                    break;
                }
                $childrenByParent[$parent][] = $item;
            }
        }
        return self::buildTree($array, $pid, $curConfig, $level, $childrenByParent);
    }

    /**
     * 判断节点 ID 能否直接用作整数数组键。
     *
     * @param mixed $id 节点 ID
     * @return bool
     */
    private static function isIntegerTreeId($id): bool
    {
        return is_int($id) || (is_string($id) && (string) (int) $id === $id);
    }

    /**
     * 按原始顺序组装某个父节点下的树。
     *
     * @param array $array 原始节点列表
     * @param mixed $pid 父节点 ID
     * @param array $config 树配置
     * @param int $level 当前层级
     * @param array|null $childrenByParent 按父节点分组的列表
     * @return array
     */
    private static function buildTree(array $array, $pid, array $config, $level, ?array $childrenByParent): array
    {
        $children = $childrenByParent === null ? $array : ($childrenByParent[$pid] ?? []);
        $nodeList = [];
        foreach ($children as $item) {
            if ($childrenByParent === null && $item[$config['parentKey']] != $pid) {
                continue;
            }
            if ($config['maxLevel'] === 0 || $level + 1 <= $config['maxLevel']) {
                if (!empty($config['levelKey'])) {
                    $item[$config['levelKey']] = $level;
                }
                $item[$config['childrenKey']] = self::buildTree(
                    $array,
                    $item[$config['idKey']],
                    $config,
                    $level + 1,
                    $childrenByParent
                );
            }
            $nodeList[] = $item;
        }
        return $nodeList;
    }

    /**
     * 根据给定的散列数组结构，以列表层级的形式来呈现树状结构(常用于列表页展示树状层级)
     * 格式如：（子节点均在父节点之后,根据level层级来决定UI如何展示）
     * [
     *  {id:1, level: 0, pid: 0},
     *  {id:2, level: 1, pid: 1},
     *  {id:3, level: 1, pid: 1},
     *  {id:4, level: 2, pid: 3},
     * ]

     * @param  array  $array
     * @param $pid
     * @param  array  $config
     * @param  int  $level
     *
     * @return array
     */
    static function arrayToTreeList(array $array, $pid, $config = [], $level = 0)
    {
        $curConfig = [
            'idKey'       => isset($config['idKey']) ? $config['idKey'] : 'id',// 节点的ID字段名
            'parentKey'   => isset($config['parentKey']) ? $config['parentKey'] : 'pid', // 父节点的ID字段名
            'maxLevel'    => isset($config['maxLevel']) ? $config['maxLevel'] : 0,// 最大层级，0为不限制。父节点算一层
            'levelKey'    => isset($config['levelKey']) ? $config['levelKey'] : 'level',// 层级的key名，按从0开始
        ];
        $result_list = [];
        self::buildTreeList($array, $pid, $curConfig, $level, $result_list);
        return $result_list;
    }

    /**
     * 递归组装扁平层级列表，避免静态变量在多次调用间串用状态。
     *
     * @param array $array 原始节点列表
     * @param mixed $pid 父节点 ID
     * @param array $curConfig 归一化配置
     * @param int   $level 当前层级
     * @param array $result_list 输出列表引用
     * @return void
     */
    private static function buildTreeList(array $array, $pid, array $curConfig, int $level, array &$result_list): void
    {
        foreach ($array as $index => $item) {
            if ($item[$curConfig['parentKey']] == $pid) {
                // 寻找下一级
                if ($curConfig['maxLevel'] === 0 || $level + 1 <= $curConfig['maxLevel']) {
                    if (!empty($curConfig['levelKey'])) {
                        $item[$curConfig['levelKey']] = $level;
                    }
                    $result_list[] = $item;
                    unset($array[$index]);
                    self::buildTreeList($array, $item[$curConfig['idKey']], $curConfig, $level + 1, $result_list);
                }
            }
        }
    }

    /**
     * 树状结构数组转为散列数组
     *
     * @param  array  $tree_array  树状结构数组
     * @param  array  $config  配置
     *
     * @return array
     */
    static function treeToArray(array $tree_array, $config = [])
    {
        $curConfig = [
            'childrenKey' => isset($config['childrenKey']) ? $config['childrenKey'] : 'children', // 子列表的key名
        ];
        $result_list = [];
        while (!empty($tree_array)) {
            // 下一层待处理列表
            $next_list = [];
            foreach ($tree_array as $i => $item) {
                if (!empty($item[$curConfig['childrenKey']])) {
                    foreach ($item[$curConfig['childrenKey']] as $j => $value) {
                        $next_list [] = $value;
                    }
                }
                unset($item[$curConfig['childrenKey']]);
                $result_list [] = $item;
            }
            $tree_array = $next_list;
        }

        return $result_list;
    }

    /**
     * 从散列数组中获取给定父ID的子节点数组
     *
     * @param  array  $array
     * @param  int  $pid
     * @param  array  $config
     *
     * @return array
     */
    static function getSonNodeFromArray(array $array = [], $pid = 0, $config = [])
    {
        $curConfig = [
            'idKey'     => isset($config['idKey']) ? $config['idKey'] : 'id',// 节点的ID字段名
            'parentKey' => isset($config['parentKey']) ? $config['parentKey'] : 'pid', // 父节点的ID字段名
            'levelKey'    => isset($config['levelKey']) ? $config['levelKey'] : 'level',// 层级的key名，层级按从0开始
        ];
        $result_list = [];
        // 下一层待处理列表
        $next_list = $array;
        // 当层的节点ID
        $current_id_list = [$pid];
        $level = 0;
        while (!empty($current_id_list)) {
            $_next_list = [];
            $_current_id_list = [];
            foreach ($next_list as $i => $item) {
                // 注入层级
                if(!empty($curConfig['levelKey'])){
                    $item[$curConfig['levelKey']] = $level;
                }
                if (in_array($item[$curConfig['parentKey']], $current_id_list)) {
                    $_current_id_list [] = $item[$curConfig['idKey']];
                    $result_list [] = $item;
                } else {
                    $_next_list [] = $item;
                }
            }
            $next_list = $_next_list;
            $current_id_list = $_current_id_list;
            $level++;
        }
        return $result_list;
    }
}
