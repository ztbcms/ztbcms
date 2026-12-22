<?php
/**
 * Author: Jayin Taung <tonjayin@gmail.com>
 */

namespace app\api\middleware;

use app\common\service\jwt\JwtService;
use think\response\Json;

class ApiAuth
{
    /**
     * 进入请求
     *
     * @param $request
     * @param \Closure $next
     *
     * @return mixed
     */
    public function handle($request, \Closure $next)
    {
        $action = (string) $request->action();
        // 优先检查尝试认证，避免同时配置在 $skipAuthActions 时被直接跳过导致无法注入登录态
        $tryAuthActions = $request->tryAuthActions ?? [];
        if (is_array($tryAuthActions) && !empty($tryAuthActions) && $this->_checkActionMatch($action, $tryAuthActions)) {
            return $this->tryAuth($request, $next);
        }
        // 跳过认证
        $skipAuthActions = $request->skipAuthActions ?? [];
        if (is_array($skipAuthActions) && !empty($skipAuthActions) && $this->_checkActionMatch($action, $skipAuthActions)) {
            // 不需要验证用户凭证
            return $next($request);
        }
        return $this->auth($request, $next, 401);
    }

    /**
     * 检测控制器的方法是否匹配
     *
     * @param mixed $action 控制器方法名
     * @param array $arr    待匹配的方法列表
     *
     * @return bool
     */
    private function _checkActionMatch($action, array $arr): bool
    {
        if (empty($arr)) {
            return false;
        }

        $normalizedArr = [];
        foreach ($arr as $item) {
            if (is_string($item)) {
                $normalizedArr[] = strtolower($item);
            }
        }
        if (empty($normalizedArr)) {
            return false;
        }

        $normalizedAction = strtolower((string) $action);
        // 是否存在, * 为忽略全部
        return in_array($normalizedAction, $normalizedArr, true) || in_array('*', $normalizedArr, true);
    }

    /**
     * 从 Authorization 请求头严格提取 Bearer Token
     *
     * @param mixed $request 请求对象
     * @return array{present: bool, token: ?string}
     */
    private function extractBearerToken($request): array
    {
        $authHeader = $request->header('Authorization');
        if (!is_string($authHeader)) {
            return ['present' => false, 'token' => null];
        }
        $trimmed = trim($authHeader);
        if ($trimmed === '') {
            return ['present' => false, 'token' => null];
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', $trimmed, $matches) !== 1) {
            return ['present' => true, 'token' => null];
        }
        return ['present' => true, 'token' => $matches[1]];
    }

    /**
     * 解析并校验 JWT 载荷与用途声明
     *
     * @param mixed  $request 请求对象
     * @param string $token   JWT 字符串
     * @return array
     */
    private function parseAuthorizationToken($request, string $token): array
    {
        $jwtService = new JwtService($this->getJwtScene($request));
        $res = $jwtService->parserToken($token);
        if (!$res['status'] || !$this->checkJwtPurpose($request, $res['data'])) {
            return [
                'status' => false,
                'data' => null,
                'msg' => $res['status'] ? 'Token无效' : $res['msg'],
            ];
        }
        return [
            'status' => true,
            'data' => $res['data'],
            'msg' => '',
        ];
    }

    /**
     * 验证用户凭证
     * @param $request
     * @param \Closure $next
     * @param $unauth_code int 未授权时返回的状态码
     * @return mixed|Json
     */
    private function auth($request, \Closure $next, $unauth_code)
    {
        // header格式: Authorization: Bearer xxxxx
        $extracted = $this->extractBearerToken($request);
        if ($extracted['token'] === null) {
            $msg = $extracted['present'] ? '凭证格式错误' : '凭证不能为空';
            return json(createReturn(false, null, $msg, $unauth_code));
        }
        $res = $this->parseAuthorizationToken($request, $extracted['token']);
        if (!$res['status']) {
            return json(createReturn(false, null, $res['msg'], $unauth_code));
        }
        // 注入登录用户信息
        $request->authorization = $res['data'];
        return $next($request);
    }

    /**
     * 尝试验证用户凭证（认证失败时不中断请求）
     * @param $request
     * @param \Closure $next
     * @return mixed|Json
     */
    private function tryAuth($request, \Closure $next)
    {
        $request->authorization = null;
        // header格式: Authorization: Bearer xxxxx
        $extracted = $this->extractBearerToken($request);
        if ($extracted['token'] === null) {
            return $next($request);
        }
        $res = $this->parseAuthorizationToken($request, $extracted['token']);
        if (!$res['status']) {
            return $next($request);
        }
        // 注入登录用户信息
        $request->authorization = $res['data'];
        return $next($request);
    }

    /**
     * 获取 JWT 场景
     *
     * 仅从服务端注入的请求上下文读取，不从用户输入决定场景。
     *
     * @param $request 请求对象
     * @return string
     */
    private function getJwtScene($request): string
    {
        $scene = trim((string)($request->jwtScene ?? 'default'));
        return $scene !== '' ? $scene : 'default';
    }

    /**
     * 获取服务端要求校验的 JWT 用途声明
     *
     * 仅从服务端注入的请求上下文读取，不从用户输入决定用途。
     *
     * @param $request 请求对象
     * @return string
     */
    private function getJwtPurpose($request): string
    {
        return trim((string)($request->jwtPurpose ?? ''));
    }

    /**
     * 校验 Token 用途声明与当前接口声明是否匹配
     *
     * @param $request
     * @param mixed $payload
     * @return bool
     */
    private function checkJwtPurpose($request, $payload): bool
    {
        $expectedPurpose = $this->getJwtPurpose($request);
        $tokenPurpose = is_array($payload) ? trim((string)($payload['purpose'] ?? '')) : '';

        return $expectedPurpose === $tokenPurpose;
    }

    /**
     * 请求返回回调
     *
     * @param \think\Response $response
     */
    public function end(\think\Response $response)
    {

    }
}
