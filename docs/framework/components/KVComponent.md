# KV 组件文档

## 概述

KV 组件（`app\common\service\kv\KV`）是 ZTBCMS 框架提供的键值对持久化存储组件，基于数据库表保存数据，并可结合 ThinkPHP 默认缓存驱动（`think\facade\Cache`）加速读取。

## 功能特性

- **键值对持久化**：基于数据库表持久化保存键值数据
- **缓存集成**：带缓存的读写方法直接调用框架默认缓存驱动（仓库默认 `file`，可按需切换为 `redis`）
- **单次插入**：提供 `addKv()`，依赖数据库主键唯一约束防止并发重复写入
- **超时清理**：支持基于 `update_time` 的超时删除方法 `delExpiredKv()`
- **静态调用**：统一通过静态方法调用，使用简洁

## 环境要求

遵循框架统一环境要求，详见 [安装框架 — 环境要求](../get-started/GetStart.md#1-环境要求)。

- Redis 为可选项：使用带缓存的方法时不强制依赖 Redis，默认复用框架 `file` 缓存驱动；多节点部署或高并发场景可按需切换为 Redis。

## 配置说明

### 数据库表结构

KV 组件对应 `KvModel`（表名 `{前缀}kv`，开启 `$autoWriteTimestamp = true`），表结构由框架安装 SQL 统一定义，详见 [tp6/app/install/data/cms.sql](../../../tp6/app/install/data/cms.sql#L314-L322)（安装时自动替换 `cms_` 前缀）。

核心字段说明：

- `key`：`varchar(255) NOT NULL`，**表主键（`PRIMARY KEY`）**，保证键名唯一及 `addKv()` 的单次插入语义
- `value`：`text NOT NULL`，存储键值文本内容
- `create_time`：`int(11) NOT NULL`，创建时间戳（整型）
- `update_time`：`int(11) NOT NULL`，更新时间戳（整型），供 `delExpiredKv()` 判断超时

### 缓存配置

`KV::setKvWithCache()`、`KV::getKvWithCache()` 与 `KV::delKv()` 直接调用 ThinkPHP 的 `think\facade\Cache` 默认缓存驱动。仓库配置文件 [tp6/config/cache.php](../../../tp6/config/cache.php) 默认使用 `file` 驱动：

```php
'default' => env('cache.driver', 'file'),
```

无需额外安装 Redis 即可直接使用带缓存的读写方法。如需切换为 Redis（例如多实例共享缓存或提升并发读取性能），可参考 [tp6/.env.example](../../../tp6/.env.example) 在 `tp6/.env` 中使用 ThinkPHP INI 分组配置（对应 `env('cache.driver')`、`env('redis.host')` 等读取键名）：

```ini
[cache]
driver=redis

[redis]
host=127.0.0.1
port=6379
password=
database=0
```

## API 接口说明

实现类：`app\common\service\kv\KV`（[tp6/app/common/service/kv/KV.php](../../../tp6/app/common/service/kv/KV.php)）。

### 基础操作方法

#### `addKv($key, $value)`

添加键值对（若 `key` 已存在则返回 `false`）。

- **参数**：`$key` (`string`) 键名；`$value` (`string`) 值（复杂结构请先序列化）
- **返回值**：`bool`（成功返回 `true`，已存在或写入失败返回 `false`）
- **说明**：依赖 `key` 主键唯一约束保证并发下的单次插入语义

```php
use app\common\service\kv\KV;

// 首次添加成功
$result = KV::addKv('user:1:name', '张三'); // true

// 重复添加失败
$result = KV::addKv('user:1:name', '李四'); // false
```

#### `setKv($key, $value)`

设置键值对（不存在则创建，已存在则覆盖）。注意该方法只写数据库，不会更新或清理缓存。

- **参数**：`$key` (`string`) 键名；`$value` (`string`) 值
- **返回值**：`bool`

```php
use app\common\service\kv\KV;

KV::setKv('user:1:name', '张三');
KV::setKv('user:1:name', '李四'); // 覆盖原有值
```

#### `getKv($key, $defaultValue = null)`

直接从数据库获取键对应的值。

- **参数**：`$key` (`string`) 键名；`$defaultValue` (`mixed`) 默认值（可选）
- **返回值**：`mixed`（命中返回数据库值，未命中返回 `$defaultValue`）

```php
use app\common\service\kv\KV;

$name = KV::getKv('user:1:name');      // 返回 '李四'
$age  = KV::getKv('user:1:age', '18'); // 不存在时返回默认值 '18'
```

#### `delKv($key)`

删除键值对，同时删除数据库记录与默认缓存中的对应键。

- **参数**：`$key` (`string`) 键名
- **返回值**：`bool`（数据库实际删除了记录时返回 `true`，否则返回 `false`）

```php
use app\common\service\kv\KV;

KV::delKv('user:1:name');
```

### 带缓存的操作方法

#### `setKvWithCache($key, $value, $ttl = 60)`

先写入数据库，写入成功后同步写入默认缓存驱动。

- **参数**：`$key` (`string`) 键名；`$value` (`string`) 值；`$ttl` (`int`) 缓存有效期（秒），默认 `60`
- **返回值**：`bool`（返回数据库写入结果；数据库写入成功后尝试写入缓存，缓存写入的布尔结果不参与返回值判断）

```php
use app\common\service\kv\KV;

// 写入数据库并缓存 5 分钟（复杂结构先 JSON 序列化）
KV::setKvWithCache('user:1:profile', json_encode($profileData, JSON_UNESCAPED_UNICODE), 300);
```

#### `getKvWithCache($key, $defaultValue = null, $ttl = 60)`

优先从默认缓存驱动读取；若缓存未命中，则回源数据库（未查到时取 `$defaultValue`）并将结果写入缓存。

- **参数**：`$key` (`string`) 键名；`$defaultValue` (`mixed`) 默认值（可选）；`$ttl` (`int`) 缓存有效期（秒），默认 `60`
- **返回值**：`mixed`

```php
use app\common\service\kv\KV;

// 若缓存未命中：查库并回填缓存
$profileJson = KV::getKvWithCache('user:1:profile', '', 300);

// 缓存有效且存在时：直接返回缓存值
$profileJson = KV::getKvWithCache('user:1:profile', '', 300);
```

### 超时管理方法

#### `delExpiredKv($key, $ttl)`

基于数据库记录的 `update_time` 判断是否超时；仅当 `time() - strtotime($model->update_time) > $ttl` 时调用 `delKv($key)` 删除记录和缓存。

- **参数**：`$key` (`string`) 键名；`$ttl` (`int`) 超时时长（秒）
- **返回值**：`bool`（已删除返回 `true`，记录不存在或未超时返回 `false`）

```php
use app\common\service\kv\KV;

// 超过 1 小时未更新时删除
$deleted = KV::delExpiredKv('task:sync:last_marker', 3600);
```

## 使用场景

### 场景 1：低频变更的配置或扩展元数据

```php
use app\common\service\kv\KV;

// 存储并缓存 1 小时
KV::setKvWithCache('ext:feature_banner', '欢迎使用', 3600);

// 优先走缓存读取
$banner = KV::getKvWithCache('ext:feature_banner', '默认公告', 3600);
```

### 场景 2：带过期清理的临时业务数据

```php
use app\common\service\kv\KV;

$key = 'verify:code:' . $phone;
KV::setKv($key, $code);

// 校验前可先清理超时记录（例如 10 分钟有效）
KV::delExpiredKv($key, 600);

$storedCode = KV::getKv($key);
if ($storedCode !== null && hash_equals((string) $storedCode, (string) $inputCode)) {
    KV::delKv($key); // 使用后立即删除
}
```

## 注意事项

1. **缓存驱动按需选择**：带缓存的方法默认走 `tp6/config/cache.php` 的默认驱动（`file`），单机无需强制配置 Redis；多实例共享缓存请切换为 `redis`。
2. **读写与清缓存边界**：`setKv()` 不会更新或清理缓存；若使用 `getKvWithCache()` 读取，写入时应配套使用 `setKvWithCache()`。若仅需清理缓存而不删除数据库记录，请调用 `think\facade\Cache::delete($key)`；调用 `delKv($key)` 会同时删除数据库记录与缓存。
3. **缓存键防冲突**：`KV` 缓存直接以 `$key` 作为 `Cache` 键名（未自动加独立前缀），建议使用 `业务:对象:ID:属性` 等具名格式避免与其他缓存键冲突。
4. **文本存储与序列化**：数据库 `value` 为 `text NOT NULL`，存入数组、对象或 `null` 前请显式序列化（如 `json_encode`）或转为字符串。
5. **主键唯一性与超时语义**：`addKv()` 依赖 `key` 主键唯一性实现单次插入（不具备自动过期释放能力）；`delExpiredKv()` 基于数据库 `update_time` 判断超时，而非缓存 TTL。

## 与其他存储方案对比

| 特性 | KV 组件 | Cache 缓存 | Session | Cookie |
|---|---|---|---|---|
| 存储位置 | 数据库 + 默认缓存（File/Redis） | File / Redis | File / Redis | 客户端浏览器 |
| 持久化 | 是（落库） | 否（受 TTL 与驱逐影响） | 否 | 可配置过期时间 |
| 跨服务器共享 | 数据库共享（缓存视驱动而定） | Redis 驱动支持 | Redis 驱动支持 | 是 |
| 适用场景 | 持久化键值、扩展元数据 | 高频热点缓存 | 用户登录会话 | 客户端轻量状态 |
