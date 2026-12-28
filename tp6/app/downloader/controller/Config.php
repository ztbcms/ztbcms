<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\controller;

use think\Request;

use app\admin\controller\AdminController;
use app\admin\service\AdminConfigService;

/**
 * 下载中心配置控制器
 */
class Config extends AdminController
{
    /** 重试次数允许最大值 */
    private const MAX_RETRY_NUM = 100;

    /** 任务超时时间最小值（秒） */
    private const MIN_TIMEOUT = 1;

    /** 任务超时时间最大值（秒） */
    private const MAX_TIMEOUT = 86400;

    /**
     * 下载中心配置页面与只读详情查询（仅限 GET；保存走独立 POST 接口 save）
     *
     * @param Request $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function index(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }

        if ($request->get('_action') === 'getDetail') {
            $adminConfigService = AdminConfigService::getInstance();
            // 获取详情
            $_config = $adminConfigService->getConfig(null, false)['data'];
            $fields = [
                'downloader_retry_switch',
                'downloader_retry_num',
                'downloader_timeout',
                'downloader_domain',
            ];
            $config = [];
            foreach ($fields as $key) {
                $config[$key] = $_config[$key] ?? '';
            }
            return self::makeJsonReturn(true, $config);
        }

        return view('index');
    }

    /**
     * 保存下载中心配置（独立写操作 POST 接口）
     *
     * @param Request $request
     *
     * @return \think\response\Json
     * @throws \Throwable
     */
    public function save(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $validated = self::validateAndNormalizeConfig([
            'downloader_retry_switch' => $request->post('downloader_retry_switch'),
            'downloader_retry_num'    => $request->post('downloader_retry_num'),
            'downloader_timeout'      => $request->post('downloader_timeout'),
            'downloader_domain'       => $request->post('downloader_domain', ''),
        ]);
        if (empty($validated['status'])) {
            return json($validated);
        }

        $res = AdminConfigService::getInstance()->updateConfig($validated['data']);
        return json($res);
    }

    /**
     * 校验并规范化下载中心配置参数
     *
     * @param array $input 原始提交参数
     *
     * @return array
     */
    public static function validateAndNormalizeConfig(array $input): array
    {
        $rawSwitch = $input['downloader_retry_switch'] ?? null;
        if (!is_scalar($rawSwitch) || is_bool($rawSwitch)) {
            return self::createReturn(false, null, '参数异常：downloader_retry_switch 必须为 0 或 1');
        }
        $retrySwitch = trim((string) $rawSwitch);
        if ($retrySwitch !== '0' && $retrySwitch !== '1') {
            return self::createReturn(false, null, '参数异常：downloader_retry_switch 必须为 0 或 1');
        }

        $rawRetryNum = $input['downloader_retry_num'] ?? null;
        if ($rawRetryNum === null || $rawRetryNum === '') {
            if ($retrySwitch === '0') {
                $retryNum = 0;
            } else {
                return self::createReturn(false, null, '参数异常：开启重试时 downloader_retry_num 必须为 1-' . self::MAX_RETRY_NUM . ' 的整数');
            }
        } else {
            $retryNum = self::parseIntInRange($rawRetryNum, 0, self::MAX_RETRY_NUM);
            if ($retryNum === null) {
                return self::createReturn(false, null, '参数异常：downloader_retry_num 必须为 0-' . self::MAX_RETRY_NUM . ' 的整数');
            }
            if ($retrySwitch === '1' && $retryNum < 1) {
                return self::createReturn(false, null, '参数异常：开启重试时 downloader_retry_num 必须为 1-' . self::MAX_RETRY_NUM . ' 的整数');
            }
        }

        $rawTimeout = $input['downloader_timeout'] ?? null;
        $timeout = self::parseIntInRange($rawTimeout, self::MIN_TIMEOUT, self::MAX_TIMEOUT);
        if ($timeout === null) {
            return self::createReturn(
                false,
                null,
                '参数异常：downloader_timeout 必须为 ' . self::MIN_TIMEOUT . '-' . self::MAX_TIMEOUT . ' 的整数'
            );
        }

        $rawDomain = $input['downloader_domain'] ?? '';
        if ($rawDomain === null) {
            $rawDomain = '';
        }
        if (!is_scalar($rawDomain) || is_bool($rawDomain)) {
            return self::createReturn(false, null, '参数异常：downloader_domain 必须为字符串');
        }
        $normalizedDomain = self::normalizeDomain((string) $rawDomain);
        if ($normalizedDomain === null) {
            return self::createReturn(false, null, '参数异常：downloader_domain 仅允许为空或合法的 http:// / https:// 域名');
        }

        return self::createReturn(true, [
            'downloader_retry_switch' => $retrySwitch,
            'downloader_retry_num'    => (string) $retryNum,
            'downloader_timeout'      => (string) $timeout,
            'downloader_domain'       => $normalizedDomain,
        ], 'ok');
    }

    /**
     * 校验并规范化下载访问域名（仅允许空串或合法 http:// / https:// origin，自动去除末尾单个 /）
     *
     * @param string $domain 原始域名
     *
     * @return string|null 合法时返回规范化后的域名，非法返回 null
     */
    public static function normalizeDomain(string $domain): ?string
    {
        $domain = trim($domain);
        if ($domain === '') {
            return '';
        }

        // 拒绝空白字符、控制字符、反斜杠及 HTML/JS 特殊字符
        if (preg_match('/[\x00-\x1F\x7F\s\\\\<>"\']/', $domain) === 1) {
            return null;
        }

        // 严格匹配原始 origin 结构，避免 parse_url 宽松截断畸形端口（如 :12ab / :+80）
        if (preg_match('/^(https?):\/\/(\[[0-9a-fA-F:.]+\]|[^\/:?#@]+)(?::([0-9]+))?\/?$/i', $domain, $matches) !== 1) {
            return null;
        }

        $scheme = strtolower($matches[1]);
        $host = $matches[2];
        if ($host === '' || !self::isValidHost($host)) {
            return null;
        }

        $portPart = '';
        if (isset($matches[3]) && $matches[3] !== '') {
            $rawPort = $matches[3];
            // 拒绝前导 0（如 :0、:080）及越界端口
            if ($rawPort[0] === '0') {
                return null;
            }
            $port = filter_var($rawPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) {
                return null;
            }
            $portPart = ':' . (int) $port;
        }

        return $scheme . '://' . $host . $portPart;
    }

    /**
     * 校验主机名是否为合法域名、IPv4 或带方括号的 IPv6
     *
     * @param string $host 主机名
     *
     * @return bool
     */
    private static function isValidHost(string $host): bool
    {
        if (strlen($host) >= 2 && $host[0] === '[' && substr($host, -1) === ']') {
            $ipv6 = substr($host, 1, -1);
            return filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        // 仅由数字与点组成的主机名（如 999.999.999.999 / 1.2.3.4.5）必须按 IPv4 严格校验，不得落回域名校验
        if (preg_match('/^[0-9.]+$/D', $host) === 1) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        }

        // 多段域名拒绝以全数字作为顶级域或以点开头/结尾
        if (strpos($host, '.') !== false) {
            if ($host[0] === '.' || substr($host, -1) === '.') {
                return false;
            }
            $labels = explode('.', $host);
            $tld = end($labels);
            if ($tld === false || preg_match('/^[0-9]+$/D', $tld) === 1) {
                return false;
            }
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * 解析指定范围内的严格整数
     *
     * @param mixed $value 原始输入
     * @param int   $min   最小值
     * @param int   $max   最大值
     *
     * @return int|null
     */
    private static function parseIntInRange($value, int $min, int $max): ?int
    {
        if (is_int($value)) {
            $intVal = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if (preg_match('/^\d+$/D', $trimmed) !== 1) {
                return null;
            }
            $filtered = filter_var($trimmed, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                return null;
            }
            $intVal = (int) $filtered;
        } else {
            return null;
        }

        return ($intVal >= $min && $intVal <= $max) ? $intVal : null;
    }
}
