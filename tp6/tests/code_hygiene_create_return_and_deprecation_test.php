<?php

use app\BaseController;
use app\ExceptionHandle;
use app\common\cronscript\CronScript;
use app\common\exception\AdminApiException;
use app\common\exception\BaseApiException;
use app\common\service\BaseService;
use think\App;
use think\Request;
use think\response\Json;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件结果
 * @param string $message   失败提示
 * @return void
 */
function assertCodeHygiene(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 提取函数或类方法的源码片段
 *
 * @param ReflectionFunctionAbstract $reflection 反射对象
 * @return string
 */
function extractCallableSource(ReflectionFunctionAbstract $reflection): string
{
    $file = $reflection->getFileName();
    $startLine = $reflection->getStartLine();
    $endLine = $reflection->getEndLine();
    if ($file === false || $startLine === false || $endLine === false) {
        throw new RuntimeException('无法读取反射源码位置');
    }

    $lines = file($file);
    if (!is_array($lines)) {
        throw new RuntimeException('读取源码文件失败: ' . $file);
    }

    return implode('', array_slice($lines, $startLine - 1, $endLine - $startLine + 1));
}

$exitCode = 0;
$errorHandlerRegistered = false;

try {
    // 1. 验证未加载 tp6/app/common.php 时，BaseService / BaseController / CronScript 仍可独立通过 PSR-4 正常工作
    $autoloadPath = dirname(__DIR__) . '/vendor/autoload.php';
    $probeScript = sprintf(
        'require %s; '
        . 'if (function_exists("createReturn")) { fwrite(STDERR, "common.php should not be loaded\n"); exit(2); } '
        . '$a = \app\common\service\BaseService::createReturn(true, ["k" => "v"], "ok"); '
        . '$b = \app\BaseController::createReturn(true, ["k" => "v"], "ok"); '
        . '$c = \app\common\cronscript\CronScript::createReturn(true, ["k" => "v"], "ok"); '
        . '$d = \app\common\service\BaseService::createReturnList(false, [], 1, 20, 0, 0); '
        . 'if ($a !== $b || $a !== $c) { fwrite(STDERR, "mismatch without common.php\n"); exit(3); } '
        . 'if ($a["code"] !== 200 || $d["code"] !== 400) { fwrite(STDERR, "unexpected default code\n"); exit(4); } '
        . 'echo "AUTOLOAD_ONLY_OK";',
        var_export($autoloadPath, true)
    );

    $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($probeScript) . ' 2>&1';
    $probeOutput = [];
    $probeExit = 0;
    exec($cmd, $probeOutput, $probeExit);
    $probeText = implode("\n", $probeOutput);
    assertCodeHygiene(
        $probeExit === 0 && strpos($probeText, 'AUTOLOAD_ONLY_OK') !== false,
        '未加载 common.php 时的独立委托验证失败: exit=' . $probeExit . ', out=' . $probeText
    );

    // 2. 启动 ThinkPHP 应用（加载 tp6/app/common.php）并注册严格错误处理器
    $app = new App(dirname(__DIR__));
    $app->initialize();

    error_reporting(E_ALL);
    set_error_handler(
        function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        }
    );
    $errorHandlerRegistered = true;

    assertCodeHygiene(function_exists('createReturn'), '应用初始化后全局函数 createReturn 应已加载');

    // 3. 验证四处入口在各参数组合下的返回结构完全一致
    $cases = [
        [
            'args' => [true],
            'expected' => ['status' => true, 'code' => 200, 'data' => [], 'msg' => ''],
        ],
        [
            'args' => [false],
            'expected' => ['status' => false, 'code' => 400, 'data' => [], 'msg' => ''],
        ],
        [
            'args' => [true, ['id' => 42], 'ok'],
            'expected' => ['status' => true, 'code' => 200, 'data' => ['id' => 42], 'msg' => 'ok'],
        ],
        [
            'args' => [false, null, 'bad request'],
            'expected' => ['status' => false, 'code' => 400, 'data' => null, 'msg' => 'bad request'],
        ],
        [
            'args' => [true, ['created' => true], 'created', 201],
            'expected' => ['status' => true, 'code' => 201, 'data' => ['created' => true], 'msg' => 'created'],
        ],
        [
            'args' => [false, ['field' => 'name'], 'forbidden', 403],
            'expected' => ['status' => false, 'code' => 403, 'data' => ['field' => 'name'], 'msg' => 'forbidden'],
        ],
        [
            'args' => [false, [], 'zero code fallback', 0],
            'expected' => ['status' => false, 'code' => 400, 'data' => [], 'msg' => 'zero code fallback'],
        ],
        [
            'args' => [true, [], 'empty string fallback', ''],
            'expected' => ['status' => true, 'code' => 200, 'data' => [], 'msg' => 'empty string fallback'],
        ],
        [
            'args' => [false, [], 'custom string code', 'E_INVALID'],
            'expected' => ['status' => false, 'code' => 'E_INVALID', 'data' => [], 'msg' => 'custom string code'],
        ],
    ];

    foreach ($cases as $idx => $case) {
        $args = $case['args'];
        $expected = $case['expected'];

        $fromService = BaseService::createReturn(...$args);
        $fromController = BaseController::createReturn(...$args);
        $fromCron = CronScript::createReturn(...$args);
        $fromGlobal = createReturn(...$args);

        assertCodeHygiene($fromService === $expected, "用例 #{$idx} BaseService::createReturn 结果不符");
        assertCodeHygiene($fromController === $expected, "用例 #{$idx} BaseController::createReturn 结果不符");
        assertCodeHygiene($fromCron === $expected, "用例 #{$idx} CronScript::createReturn 结果不符");
        assertCodeHygiene($fromGlobal === $expected, "用例 #{$idx} createReturn 结果不符");
    }

    $jsonSuccess = BaseController::returnSuccessJson(['ok' => 1], 'done', 201);
    assertCodeHygiene(
        $jsonSuccess instanceof Json
        && $jsonSuccess->getData() === ['status' => true, 'code' => 201, 'data' => ['ok' => 1], 'msg' => 'done'],
        'BaseController::returnSuccessJson 返回内容与 createReturn 不一致'
    );

    $jsonError = BaseController::returnErrorJson('failed', ['detail' => 'err']);
    assertCodeHygiene(
        $jsonError instanceof Json
        && $jsonError->getData() === ['status' => false, 'code' => 400, 'data' => ['detail' => 'err'], 'msg' => 'failed'],
        'BaseController::returnErrorJson 返回内容与 createReturn 不一致'
    );

    // 4. 源码检查：确认 BaseController / CronScript / common.php 均委托至 BaseService::createReturn，无重复实现
    $controllerSource = extractCallableSource(new ReflectionMethod(BaseController::class, 'createReturn'));
    assertCodeHygiene(
        strpos($controllerSource, 'BaseService::createReturn(') !== false
        && strpos($controllerSource, '$status ? 200 : 400') === false,
        'BaseController::createReturn 应委托给 BaseService::createReturn'
    );

    $cronSource = extractCallableSource(new ReflectionMethod(CronScript::class, 'createReturn'));
    assertCodeHygiene(
        strpos($cronSource, 'BaseService::createReturn(') !== false
        && strpos($cronSource, '$status ? 200 : 400') === false,
        'CronScript::createReturn 应委托给 BaseService::createReturn'
    );

    $globalSource = extractCallableSource(new ReflectionFunction('createReturn'));
    assertCodeHygiene(
        strpos($globalSource, 'BaseService::createReturn(') !== false
        && strpos($globalSource, '$status ? 200 : 400') === false,
        'common.php 中的 createReturn 应委托给 BaseService::createReturn'
    );

    // 5. 验证无调用全局函数 now_ms() / now_us() 已标记 @deprecated 且仍保持静默向后兼容
    $nowMsDoc = (new ReflectionFunction('now_ms'))->getDocComment();
    $nowUsDoc = (new ReflectionFunction('now_us'))->getDocComment();
    assertCodeHygiene(
        is_string($nowMsDoc) && strpos($nowMsDoc, '@deprecated') !== false,
        'now_ms() 应包含 @deprecated 注解'
    );
    assertCodeHygiene(
        is_string($nowUsDoc) && strpos($nowUsDoc, '@deprecated') !== false,
        'now_us() 应包含 @deprecated 注解'
    );

    $ms = now_ms();
    $us = now_us();
    assertCodeHygiene(is_int($ms) && $ms > 1700000000000, 'now_ms() 应返回毫秒级正整数，实际: ' . var_export($ms, true));
    assertCodeHygiene(is_int($us) && $us > 1700000000000000, 'now_us() 应返回微秒级正整数，实际: ' . var_export($us, true));

    // 6. 验证 AdminApiException 已标记 @deprecated，且 ExceptionHandle 合并分支后渲染行为与原实现完全一致
    $adminApiExDoc = (new ReflectionClass(AdminApiException::class))->getDocComment();
    assertCodeHygiene(
        is_string($adminApiExDoc) && strpos($adminApiExDoc, '@deprecated') !== false,
        'AdminApiException 应包含 @deprecated 注解'
    );

    $exceptionHandle = new ExceptionHandle($app);
    $request = new Request();

    $baseResp = $exceptionHandle->render($request, new BaseApiException('api error', 422, ['field' => 'email']));
    assertCodeHygiene(
        $baseResp instanceof Json
        && $baseResp->getData() === [
            'status' => false,
            'msg'    => 'api error',
            'code'   => 422,
            'data'   => ['field' => 'email'],
        ],
        'ExceptionHandle 渲染 BaseApiException 结果不符合预期'
    );

    $adminResp = $exceptionHandle->render($request, new AdminApiException('admin api error', 403, ['role' => 'guest']));
    assertCodeHygiene(
        $adminResp instanceof Json
        && $adminResp->getData() === [
            'status' => false,
            'msg'    => 'admin api error',
            'code'   => 403,
            'data'   => ['role' => 'guest'],
        ],
        'ExceptionHandle 渲染 AdminApiException 结果不符合预期'
    );

    $exceptionHandleSource = file_get_contents(dirname(__DIR__) . '/app/ExceptionHandle.php');
    assertCodeHygiene(
        is_string($exceptionHandleSource)
        && strpos($exceptionHandleSource, '$e instanceof BaseApiException || $e instanceof AdminApiException') !== false,
        'ExceptionHandle.php 应将 BaseApiException 与 AdminApiException 的重复渲染分支合并'
    );

    echo "code_hygiene_create_return_and_deprecation_test passed\n";
} catch (Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, 'code_hygiene_create_return_and_deprecation_test failed: ' . $e->getMessage() . "\n");
} finally {
    if ($errorHandlerRegistered) {
        restore_error_handler();
    }
}

exit($exitCode);
