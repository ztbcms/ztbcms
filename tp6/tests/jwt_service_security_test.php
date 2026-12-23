<?php

declare(strict_types=1);

use app\common\service\jwt\JwtService;
use think\App;
use think\facade\Config;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertJwt(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertJwtSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                '断言失败: %s | 预期: %s | 实际: %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

function withJwtConfig(array $overrides, callable $callback): void
{
    $original = Config::get('jwt');
    $current = is_array($original) ? $original : ['scene' => []];
    foreach ($overrides as $scene => $sceneConfig) {
        $current['scene'][$scene] = array_merge($current['scene'][$scene] ?? [], $sceneConfig);
    }
    Config::set($current, 'jwt');
    try {
        $callback();
    } finally {
        Config::set($original, 'jwt');
    }
}

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->initialize();

    withJwtConfig([
        'default' => ['secret_key' => 'test-default-secret-key-207', 'algorithm' => 'HS256', 'ttl' => 7200],
        'upload' => ['secret_key' => 'test-upload-secret-key-207', 'ttl' => 300],
        'no_ttl' => ['secret_key' => 'test-nottl-secret-key-207', 'ttl' => 0],
        'neg_ttl' => ['secret_key' => 'test-negttl-secret-key-207', 'ttl' => -10],
        'str_ttl' => ['secret_key' => 'test-strttl-secret-key-207', 'ttl' => '120'],
        'float_ttl' => ['secret_key' => 'test-floatttl-secret-key-207', 'ttl' => 12.5],
        'alg_hs512' => ['secret_key' => 'test-hs512-secret-key-207', 'algorithm' => 'HS512', 'ttl' => 60],
        'alg_none' => ['secret_key' => 'test-none-secret-key-207', 'algorithm' => 'none'],
        'alg_empty' => ['secret_key' => 'test-empty-secret-key-207', 'algorithm' => ''],
        'alg_unknown' => ['secret_key' => 'test-unk-secret-key-207', 'algorithm' => 'HS999'],
        'alg_null' => ['secret_key' => 'test-null-secret-key-207', 'algorithm' => null],
        'alg_array' => ['secret_key' => 'test-arr-secret-key-207', 'algorithm' => ['HS256']],
    ], function (): void {
        // 1. default 场景自动填充 iat 和 exp = iat + 7200
        $defaultJwt = new JwtService('default');
        $before = time();
        $token = $defaultJwt->createToken(['uid' => 42]);
        $after = time();
        $parsed = $defaultJwt->parserToken($token);
        assertJwtSame(true, $parsed['status'], 'default token 应解析成功');
        $data = $parsed['data'];
        assertJwtSame(42, $data['uid'], 'payload uid 应保留');
        assertJwt(isset($data['iat']) && $data['iat'] >= $before && $data['iat'] <= $after, '应自动补齐 iat');
        assertJwtSame($data['iat'] + 7200, $data['exp'], 'default exp 应等于 iat + 7200');

        // 2. upload 场景自动填充 exp = iat + 300
        $uploadJwt = new JwtService('upload');
        $uToken = $uploadJwt->createToken(['uid' => 7, 'purpose' => 'upload']);
        $uParsed = $uploadJwt->parserToken($uToken);
        assertJwtSame(true, $uParsed['status'], 'upload token 应解析成功');
        assertJwtSame($uParsed['data']['iat'] + 300, $uParsed['data']['exp'], 'upload exp 应等于 iat + 300');

        // 3. 显式传入 exp 与 iat 时保持原值不被覆盖
        $fixedIat = time() - 10;
        $fixedExp = time() + 999;
        $customToken = $defaultJwt->createToken(['uid' => 9, 'iat' => $fixedIat, 'exp' => $fixedExp]);
        $customParsed = $defaultJwt->parserToken($customToken);
        assertJwtSame(true, $customParsed['status'], '自定义 exp token 应解析成功');
        assertJwtSame($fixedIat, $customParsed['data']['iat'], '显式 iat 不应被覆盖');
        assertJwtSame($fixedExp, $customParsed['data']['exp'], '显式 exp 不应被覆盖');

        // 4. 显式传入过去 exp 的 token 应解析失败
        $expiredToken = $defaultJwt->createToken(['uid' => 9, 'exp' => time() - 60]);
        $expiredParsed = $defaultJwt->parserToken($expiredToken);
        assertJwtSame(false, $expiredParsed['status'], '已过期 token 必须解析失败');

        // 5. exp 为 null 时应按场景 ttl 自动补齐
        $nullExpToken = $defaultJwt->createToken(['uid' => 11, 'exp' => null, 'iat' => null]);
        $nullExpParsed = $defaultJwt->parserToken($nullExpToken);
        assertJwtSame(true, $nullExpParsed['status'], 'exp=null 应自动填充 ttl 并解析成功');
        assertJwtSame($nullExpParsed['data']['iat'] + 7200, $nullExpParsed['data']['exp'], 'exp=null 时应按 ttl 填充');

        // 6. ttl 为 0 / 负数 / 非整数时不强行写 exp；正整数字符串正常应用
        $noTtlData = (new JwtService('no_ttl'))->parserToken((new JwtService('no_ttl'))->createToken(['uid' => 1]))['data'];
        assertJwt(!array_key_exists('exp', $noTtlData), 'ttl=0 时不应强制写入 exp');
        $negTtlData = (new JwtService('neg_ttl'))->parserToken((new JwtService('neg_ttl'))->createToken(['uid' => 1]))['data'];
        assertJwt(!array_key_exists('exp', $negTtlData), 'ttl<0 时不应强制写入 exp');
        $floatTtlData = (new JwtService('float_ttl'))->parserToken((new JwtService('float_ttl'))->createToken(['uid' => 1]))['data'];
        assertJwt(!array_key_exists('exp', $floatTtlData), '浮点 ttl 不应强行写入 exp');
        $strTtlData = (new JwtService('str_ttl'))->parserToken((new JwtService('str_ttl'))->createToken(['uid' => 1]))['data'];
        assertJwtSame($strTtlData['iat'] + 120, $strTtlData['exp'], '正整数字符串 ttl 应正常应用');

        // 7. parserToken 非法输入（含 PHP 8 TypeError 触发值）全部返回 status=false
        $invalidTokens = [null, '', '   ', [], ['token' => 'abc'], 123, 0, true, false, new stdClass(), 'not-a-jwt', 'a.b.c'];
        foreach ($invalidTokens as $badToken) {
            $res = $defaultJwt->parserToken($badToken);
            assertJwtSame(false, $res['status'], '非法 token 必须返回 status=false: ' . var_export($badToken, true));
            assertJwtSame('Token无效', $res['msg'], '非法 token 提示应统一为 Token无效');
        }

        // 8. 非法算法在构造函数抛异常；合法 HS512 正常签发解析
        foreach (['alg_none', 'alg_empty', 'alg_unknown', 'alg_null', 'alg_array'] as $badScene) {
            $thrown = false;
            try {
                new JwtService($badScene);
            } catch (\Throwable $e) {
                $thrown = true;
                assertJwt(strpos($e->getMessage(), 'Unsupported JWT algorithm:') === 0, "场景 {$badScene} 异常信息应指明算法不支持");
            }
            assertJwt($thrown, "非法算法场景 {$badScene} 必须抛出异常");
        }

        $hs512 = new JwtService('alg_hs512');
        $hs512Parsed = $hs512->parserToken($hs512->createToken(['uid' => 512]));
        assertJwtSame(true, $hs512Parsed['status'], '合法算法 HS512 应正常签发和解析');
        assertJwtSame(512, $hs512Parsed['data']['uid'], 'HS512 payload 应完整');
    });

    echo "ALL TESTS PASSED: jwt_service_security_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
}

exit($exitCode);
