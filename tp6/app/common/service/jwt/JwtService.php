<?php
/**
 * Author: Jayin Taung <tonjayin@gmail.com>
 */

namespace app\common\service\jwt;

use app\common\service\BaseService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use think\Exception;

/**
 * Jwt服务
 */
class JwtService extends BaseService
{
    private const ALLOWED_ALGORITHMS = [
        'HS256',
        'HS384',
        'HS512',
        'RS256',
        'RS384',
        'RS512',
        'ES256',
        'ES256K',
        'ES384',
        'EdDSA',
    ];

    private $config = null;

    public function __construct($scene = 'default')
    {
        $scenes = config('jwt.scene');
        throw_if(!isset($scenes[$scene]), new Exception('Not found scene:' . $scene));
        $this->config = array_merge($scenes['default'], $scenes[$scene]);
        throw_if(
            trim((string)($this->config['secret_key'] ?? '')) === '',
            new Exception('JWT secret key is not configured:' . $scene)
        );
        $algorithm = $this->config['algorithm'] ?? null;
        if (!is_string($algorithm) || !in_array($algorithm, self::ALLOWED_ALGORITHMS, true)) {
            $display = is_scalar($algorithm) ? (string)$algorithm : gettype($algorithm);
            throw new Exception('Unsupported JWT algorithm:' . $display);
        }
    }

    /**
     * 创建jwt
     * @param array $payload
     * @return string
     */
    function createToken(array $payload = [])
    {
        if (!array_key_exists('exp', $payload) || $payload['exp'] === null) {
            $ttl = $this->config['ttl'] ?? null;
            if (is_int($ttl) || (is_string($ttl) && ctype_digit($ttl))) {
                $ttlSeconds = (int)$ttl;
                if ($ttlSeconds > 0) {
                    $now = time();
                    if (!array_key_exists('iat', $payload) || $payload['iat'] === null) {
                        $payload['iat'] = $now;
                    }
                    $payload['exp'] = $now + $ttlSeconds;
                }
            }
        }
        return JWT::encode($payload, $this->config['secret_key'], $this->config['algorithm']);
    }

    /**
     * 解析jwt
     * @param mixed $token
     * @return array
     */
    function parserToken($token)
    {
        if (!is_string($token) || trim($token) === '') {
            return self::createReturn(false, null, 'Token无效');
        }
        try {
            $info = JWT::decode($token, new Key($this->config['secret_key'], $this->config['algorithm']));
            return self::createReturn(true, json_decode(json_encode($info), true), 'OK');
        } catch (\Throwable $exception) {
            return self::createReturn(false, null, 'Token无效');
        }
    }
}
