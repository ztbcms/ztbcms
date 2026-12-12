<?php

namespace app\admin\controller;

use think\App;
use think\facade\View;
use think\response\Json;

use app\admin\service\AdminConfigService;
use app\BaseController;

/**
 * 管理后台基础控制器
 *  - 权限、登录校验
 *  但凡涉及到管理后台的，请务必继承此类
 *
 * @package app\admin\controller
 */
class AdminController extends BaseController
{
    /**
     * 无需登录的方法,同时也就不需要鉴权了
     *
     * @var array
     */
    public $noNeedLogin = [];

    /**
     * 无需鉴权的方法,但需要登录
     *
     * @var array
     */
    public $noNeedPermission = [];

    // 引入中间件
    protected $middleware = [
        // 启用session
        \think\middleware\SessionInit::class,
        // 用户登录、权限验证
        \app\admin\middleware\AdminAuth::class,
        // 后台会话 CSRF 校验
        \app\common\middleware\AdminCsrf::class,
        // 操作日志记录
        \app\admin\middleware\OperationLog::class,
    ];

    public function __construct(App $app)
    {
        parent::__construct($app);
        // 往请求注入
        $app->request->noNeedLogin = $this->noNeedLogin ?? [];
        $app->request->noNeedPermission = $this->noNeedPermission ?? [];

        // 视图注入配置信息 $_Config
        $config = AdminConfigService::getInstance()->getConfig()['data'];
        View::assign('_Config', $config);
    }

    /**
     * 校验当前请求是否为指定的严格 HTTP 方法（同时核对原始方法与解析后方法，防 _method / X-HTTP-Method-Override 绕过）
     *
     * @param string             $expectedMethod 期望的 HTTP 方法（如 GET、POST）
     * @param \think\Request|null $request        可选请求实例，未传时取当前容器请求
     * @return bool
     */
    protected static function isStrictHttpMethod(string $expectedMethod, ?\think\Request $request = null): bool
    {
        $expected = strtoupper(trim($expectedMethod));
        if ($expected === '') {
            return false;
        }
        if ($request !== null) {
            $rawMethod = strtoupper((string) $request->method(true));
            $resolvedMethod = strtoupper((string) $request->method());
        } else {
            $rawMethod = strtoupper((string) \think\facade\Request::method(true));
            $resolvedMethod = strtoupper((string) \think\facade\Request::method());
        }
        return $rawMethod === $expected && $resolvedMethod === $expected;
    }

    /**
     * 返回不允许当前 HTTP 方法的 JSON 错误响应
     *
     * @param string $allowedMethod 允许的 HTTP 方法（默认 POST）
     * @return Json
     */
    protected static function returnMethodNotAllowedJson(string $allowedMethod = 'POST'): Json
    {
        $method = strtoupper(trim($allowedMethod)) ?: 'POST';
        return self::makeJsonReturn(false, null, '仅支持 ' . $method . ' 请求', 405)
            ->code(405)
            ->header(['Allow' => $method]);
    }
}
