<?php

namespace app\common\middleware;

use Closure;
use think\facade\Config;
use think\Request;
use think\Response;

/**
 * 支持跨域请求中间件（基于白名单校验，无实例状态污染）
 */
class Cors
{
    /**
     * 默认响应头模板（只读基准，handle() 中严禁原地修改）
     *
     * @var array
     */
    protected $header = [
        'Access-Control-Max-Age'       => 3600,
        'Access-Control-Allow-Methods' => 'GET, POST, PATCH, PUT, DELETE, OPTIONS',
        // 浏览器要求预检显式允许 Authorization。
        'Access-Control-Allow-Headers' => 'Authorization, Content-Type, X-Requested-With, Accept, Origin',
    ];

    /**
     * 允许跨域请求
     *
     * @param Request $request
     * @param Closure $next
     *
     * @return mixed|Response
     */
    public function handle(Request $request, Closure $next)
    {
        $corsResult = $this->resolveCorsHeaders($request);
        $headers = $corsResult['headers'];
        $varyOrigin = $corsResult['vary_origin'];

        if ($request->isOptions()) {
            $response = response('', 200);
            return $this->applyHeaders($response, $headers, $varyOrigin);
        }

        $response = $next($request);
        if ($response instanceof Response) {
            return $this->applyHeaders($response, $headers, $varyOrigin);
        }

        return $response;
    }

    /**
     * 基于当前请求与配置构造本次请求的独立 CORS 响应头（不修改任何实例属性）
     *
     * @param Request $request
     * @return array{headers: array<string, string|int>, vary_origin: bool}
     */
    protected function resolveCorsHeaders(Request $request): array
    {
        $config = Config::get('cors', []);
        if (!is_array($config)) {
            $config = [];
        }

        $allowedOrigins = $this->normalizeOriginWhitelist($config['allowed_origins'] ?? []);
        $allowCredentials = $this->parseBoolConfig($config['allow_credentials'] ?? false, false);
        $hasWildcard = in_array('*', $allowedOrigins, true);
        $explicitOrigins = array_values(array_filter($allowedOrigins, static function (string $item): bool {
            return $item !== '*';
        }));

        $rawOrigin = $request->header('Origin');
        $normalizedRequestOrigin = $this->normalizeRequestOrigin($rawOrigin);

        $headers = [];
        // 存在具体域名白名单时响应随 Origin 变化，必须附加 Vary: Origin 防代理/CDN 缓存污染
        $varyOrigin = !empty($explicitOrigins);

        $matchedOrigin = null;
        if ($normalizedRequestOrigin !== null && !empty($explicitOrigins)) {
            if (in_array($normalizedRequestOrigin['normalized'], $explicitOrigins, true)) {
                $matchedOrigin = $normalizedRequestOrigin['raw'];
            }
        }

        if ($matchedOrigin !== null) {
            // 显式命中白名单：反射合法 Origin，按配置决定是否下发 Allow-Credentials
            $headers['Access-Control-Allow-Origin'] = $matchedOrigin;
            $varyOrigin = true;
            if ($allowCredentials) {
                $headers['Access-Control-Allow-Credentials'] = 'true';
            }
            $headers = array_merge($headers, $this->buildCommonCorsHeaders($config, $allowCredentials));
        } elseif ($hasWildcard) {
            // 显式配置 '*' 通配：固定返回 '*'，严格禁止与 Access-Control-Allow-Credentials 同时输出
            $headers['Access-Control-Allow-Origin'] = '*';
            $headers = array_merge($headers, $this->buildCommonCorsHeaders($config, false));
        }

        return [
            'headers'     => $headers,
            'vary_origin' => $varyOrigin,
        ];
    }

    /**
     * 构造允许方法、允许头、暴露头与预检缓存头
     *
     * @param array $config
     * @param bool  $withCredentials
     * @return array<string, string|int>
     */
    protected function buildCommonCorsHeaders(array $config, bool $withCredentials): array
    {
        $maxAgeInt = $this->parseNonNegativeIntConfig(
            $config['max_age'] ?? $this->header['Access-Control-Max-Age'],
            (int) $this->header['Access-Control-Max-Age']
        );

        $methods = $this->formatHeaderList(
            $config['allowed_methods'] ?? $this->header['Access-Control-Allow-Methods'],
            false
        );
        $allowedHeaders = $this->formatHeaderList(
            $config['allowed_headers'] ?? $this->header['Access-Control-Allow-Headers'],
            $withCredentials
        );
        $exposedHeaders = $this->formatHeaderList(
            $config['exposed_headers'] ?? [],
            $withCredentials
        );

        $headers = [
            'Access-Control-Max-Age'       => $maxAgeInt,
            'Access-Control-Allow-Methods' => $methods !== '' ? $methods : $this->header['Access-Control-Allow-Methods'],
            'Access-Control-Allow-Headers' => $allowedHeaders !== '' ? $allowedHeaders : $this->header['Access-Control-Allow-Headers'],
        ];

        if ($exposedHeaders !== '') {
            $headers['Access-Control-Expose-Headers'] = $exposedHeaders;
        }

        return $headers;
    }

    /**
     * 将 CORS 头应用到响应对象：按大小写不敏感清理下游残留 CORS 授权头，并安全合并 Vary: Origin
     *
     * @param Response $response
     * @param array    $headers
     * @param bool     $varyOrigin
     * @return Response
     */
    protected function applyHeaders(Response $response, array $headers, bool $varyOrigin): Response
    {
        $existingHeaders = $response->getHeader();
        if (!is_array($existingHeaders)) {
            $existingHeaders = [];
        }

        // 统一管理的 CORS 响应头集合（大小写不敏感清理下游残留，防止绕过白名单或残留 Allow-Credentials）
        $managedCorsKeys = [
            'access-control-allow-origin'      => true,
            'access-control-allow-credentials' => true,
            'access-control-allow-methods'     => true,
            'access-control-allow-headers'     => true,
            'access-control-max-age'           => true,
        ];

        $existingVaryValues = [];
        $cleanedHeaders = [];
        foreach ($existingHeaders as $name => $value) {
            $lowerName = strtolower((string) $name);
            if (isset($managedCorsKeys[$lowerName])) {
                continue;
            }
            if ($lowerName === 'access-control-expose-headers' && isset($headers['Access-Control-Expose-Headers'])) {
                continue;
            }
            if ($lowerName === 'vary') {
                if (is_string($value) && trim($value) !== '') {
                    $existingVaryValues[] = $value;
                }
                continue;
            }
            $cleanedHeaders[$name] = $value;
        }

        foreach ($headers as $name => $value) {
            $cleanedHeaders[$name] = $value;
        }

        if ($varyOrigin) {
            $cleanedHeaders['Vary'] = $this->mergeVaryOrigin($existingVaryValues);
        } elseif (!empty($existingVaryValues)) {
            $cleanedHeaders['Vary'] = implode(', ', $existingVaryValues);
        }

        $this->replaceResponseHeaders($response, $cleanedHeaders);

        return $response;
    }

    /**
     * 替换 ThinkPHP Response 实例的内部响应头数组（解决 Response::header() 仅做 array_merge 无法删键的问题）
     *
     * @param Response $response
     * @param array    $headers
     * @return void
     */
    protected function replaceResponseHeaders(Response $response, array $headers): void
    {
        $setter = \Closure::bind(
            static function (Response $target, array $newHeaders): void {
                $target->header = $newHeaders;
            },
            null,
            Response::class
        );
        $setter($response, $headers);
    }

    /**
     * 合并 Vary 响应头，避免覆盖既有 Vary 值或重复添加 Origin；已有 '*' 时保留其语义
     *
     * @param string[] $existingVaryValues
     * @return string
     */
    protected function mergeVaryOrigin(array $existingVaryValues): string
    {
        $parts = [];
        $seenLower = [];
        $hasOrigin = false;

        foreach ($existingVaryValues as $rawVary) {
            foreach (explode(',', $rawVary) as $part) {
                $trimmed = trim($part);
                if ($trimmed === '') {
                    continue;
                }
                if ($trimmed === '*') {
                    return '*';
                }
                $lower = strtolower($trimmed);
                if ($lower === 'origin') {
                    $hasOrigin = true;
                }
                if (!isset($seenLower[$lower])) {
                    $seenLower[$lower] = true;
                    $parts[] = $trimmed;
                }
            }
        }

        if (!$hasOrigin) {
            $parts[] = 'Origin';
        }

        return implode(', ', $parts);
    }

    /**
     * 规范化白名单 Origin 列表
     *
     * @param mixed $origins
     * @return string[]
     */
    protected function normalizeOriginWhitelist($origins): array
    {
        if (is_string($origins)) {
            $items = explode(',', $origins);
        } elseif (is_array($origins)) {
            $items = $origins;
        } else {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed === '') {
                continue;
            }
            if ($trimmed === '*') {
                $result[] = '*';
                continue;
            }
            // 允许运维在白名单中误带末尾斜杠，统一去除后严格校验
            $trimmed = rtrim($trimmed, '/');
            $parsed = $this->normalizeRequestOrigin($trimmed);
            if ($parsed !== null) {
                $result[] = $parsed['normalized'];
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * 校验并规范化单个 Origin 值（仅接受合法 http/https 源，拒绝 CRLF、null、路径/查询串/凭据）
     *
     * @param mixed $origin
     * @return array{raw: string, normalized: string}|null
     */
    protected function normalizeRequestOrigin($origin): ?array
    {
        if (!is_string($origin)) {
            return null;
        }

        $trimmed = trim($origin);
        if ($trimmed === '' || strcasecmp($trimmed, 'null') === 0) {
            return null;
        }

        // 防响应头注入
        if (preg_match('/[\r\n\x00-\x1F\x7F]/', $trimmed) === 1) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        // Origin 规范不得包含 userinfo、path、query、fragment
        if (
            isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['path']) && $parts['path'] !== '')
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            return null;
        }

        $normalized = $scheme . '://' . $host;
        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            if ($port < 1 || $port > 65535) {
                return null;
            }
            $normalized .= ':' . $port;
        }

        // 确保原始字符串在忽略大小写下与规范 Origin 严格等价（拒绝隐蔽多余字符如尾部冒号或空白）
        if (strcasecmp($trimmed, $normalized) !== 0) {
            return null;
        }

        return [
            'raw'        => $trimmed,
            'normalized' => $normalized,
        ];
    }

    /**
     * 将请求头/方法列表规范化为逗号分隔字符串
     *
     * @param mixed $value
     * @param bool  $stripWildcard 携带凭证时按 Fetch 规范剔除 '*'
     * @return string
     */
    protected function formatHeaderList($value, bool $stripWildcard): string
    {
        if (is_string($value)) {
            $items = explode(',', $value);
        } elseif (is_array($value)) {
            $items = $value;
        } else {
            return '';
        }

        $clean = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed === '' || preg_match('/[\r\n]/', $trimmed) === 1) {
                continue;
            }
            if ($stripWildcard && $trimmed === '*') {
                continue;
            }
            $clean[] = $trimmed;
        }

        return implode(', ', array_values(array_unique($clean)));
    }

    /**
     * 严格解析布尔配置（避免 (bool) 'false' 被误判为 true）
     *
     * @param mixed $value
     * @param bool  $default
     * @return bool
     */
    protected function parseBoolConfig($value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['1', 'true', 'on', 'yes'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'off', 'no'], true)) {
                return false;
            }
        }

        return $default;
    }

    /**
     * 严格解析非负整数配置
     *
     * @param mixed $value
     * @param int   $default
     * @return int
     */
    protected function parseNonNegativeIntConfig($value, int $default): int
    {
        if (is_bool($value) || !is_scalar($value)) {
            return max(0, $default);
        }
        if (is_int($value)) {
            return $value >= 0 ? $value : max(0, $default);
        }
        if (!is_string($value)) {
            return max(0, $default);
        }
        $trimmed = trim($value);
        if ($trimmed === '' || !preg_match('/^(0|[1-9]\d*)$/', $trimmed)) {
            return max(0, $default);
        }
        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $parsed === false ? max(0, $default) : (int) $parsed;
    }
}
