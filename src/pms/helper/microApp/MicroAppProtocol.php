<?php

namespace pms\helper\microApp;

use pms\helper\fetch\Client;
use pms\helper\fetch\Envelope;
use pms\helper\fetch\JsonValue;
use pms\helper\fetch\Response;

/**
 * 微服务通信协议：请求头、标准信息接口路径、信封构造与统一响应解析。
 * 契约见 APM《microApp 网关与服务协议》。
 */
final class MicroAppProtocol
{
    /** 调用方出示的被调方 Key：调用微服务为微服务的 api_key，回调网关为该网关给本服务单独配发的回调 Key。 */
    public const HEADER_KEY = 'X-Micro-App-Key';

    /** 调用方名称：宿主内部调用为 server，网关转发为 gateway，微服务为自身 vendor/package。 */
    public const HEADER_CALLER = 'X-Micro-App-Caller';

    /** 网关名称，即宿主 micro-gateway.caller。宿主调用时为自身名称，微服务主动请求时为目标网关。 */
    public const HEADER_GATEWAY = 'X-Micro-App-Gateway';

    /** 微服务主动请求网关时等待响应的秒数，0 为不限时。 */
    public const HEADER_TIMEOUT = 'X-Micro-App-Timeout';

    /** 网关鉴权后的用户身份，Base64URL 编码的 JSON。 */
    public const HEADER_IDENTITY = 'X-Micro-App-Identity';

    /** 网关转发时外部请求的协议、主机与网关前缀，用于生成对外地址。 */
    public const HEADER_FORWARDED_PROTO = 'X-Forwarded-Proto';
    public const HEADER_FORWARDED_HOST = 'X-Forwarded-Host';
    public const HEADER_FORWARDED_PREFIX = 'X-Forwarded-Prefix';
    public const HEADER_FORWARDED_FOR = 'X-Forwarded-For';

    /** 宿主内部调用的调用方名称。 */
    public const CALLER_SERVER = 'server';

    /** 网关转发外部请求的调用方名称。 */
    public const CALLER_GATEWAY = 'gateway';

    /** 标准信息接口：服务声明、健康、广播接收、声明文件、管理端配置文件、接口描述、后台任务查询。 */
    public const PATH_MANIFEST = '/.micro-app/manifest';
    public const PATH_HEALTH = '/.micro-app/health';
    public const PATH_BROADCAST = '/.micro-app/broadcast';
    public const PATH_ASSET = '/.micro-app/asset';
    public const PATH_CONFIG_FILE = '/.micro-app/config-file';
    public const PATH_DESCRIBE = '/.micro-app/describe';
    public const PATH_JOB = '/.micro-app/job';
    /** 宿主请求当前微服务优雅退出，由进程管理器重新启动。 */
    public const PATH_RESTART = '/.micro-app/restart';

    /** 被调方暂不可用：传输失败、依赖服务无响应；声明重试间隔的后台接口以此 code 失败时延迟重试。 */
    public const CODE_UNAVAILABLE = 503;

    /**
     * 公开接口可声明一个必填末段参数，如 /Order/Callback/{id}。
     * 网关按原接口检查方法和权限，服务端用同一规则提取参数。
     *
     * @return array{path:string, params:array<string,string>}|null
     */
    public static function publicRoute(array $rules, string $path): ?array
    {
        foreach ($rules as $rule) {
            if (!str_contains($rule, '{')
                || !preg_match('~^((?:/[A-Za-z][A-Za-z0-9_]*)+)/\{([A-Za-z_][A-Za-z0-9_]*)\}$~D', $rule, $match)) {
                continue;
            }
            [, $base, $name] = $match;
            if ($path === $base || $path === $base . '/') {
                throw new MicroAppException('微服务接口缺少路径参数', 404);
            }
            if (str_starts_with($path, $base . '/')) {
                $value = substr($path, strlen($base) + 1);
                if (preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]*$~D', $value)) {
                    return ['path' => $base, 'params' => [$name => $value]];
                }
            }
        }
        return null;
    }

    /**
     * 构造调用微服务、宿主接口的请求信封：GET、HEAD 的输入转为 query，其余方法以 JSON 请求体发送。
     *
     * @param string $baseUrl 被调方地址，http(s)://主机[:端口][/前缀]
     * @param string $apiKey 被调方接入 Key
     * @param string $caller 调用方名称
     * @param string $method 请求方法
     * @param string $path 被调方路径，以 / 开头
     * @param array|null $input 业务参数
     * @param MicroAppIdentity|null $identity 用户身份，宿主调用时按需传递
     * @param int $timeout 整体超时秒数，0 为永不超时
     * @param string|null $gateway 网关名称，宿主调用微服务时传递
     * @return Envelope
     */
    public static function envelope(
        string $baseUrl,
        string $apiKey,
        string $caller,
        string $method,
        string $path,
        ?array $input = null,
        ?MicroAppIdentity $identity = null,
        int $timeout = 30,
        ?string $gateway = null,
    ): Envelope {
        if (!str_starts_with($path, '/')) {
            throw new MicroAppException('微服务调用路径须以 / 开头：' . $path);
        }
        $method = strtoupper($method);
        $headers = [
            self::HEADER_KEY => [$apiKey],
            self::HEADER_CALLER => [$caller],
            'Accept' => ['application/json'],
        ];
        if ($gateway !== null) {
            $headers[self::HEADER_GATEWAY] = [$gateway];
        }
        if ($identity !== null) {
            $headers[self::HEADER_IDENTITY] = [$identity->encode()];
        }
        $request = [
            'url' => rtrim($baseUrl, '/') . $path,
            'method' => $method,
            'headers' => $headers,
            'timeout' => $timeout,
        ];
        if ($input !== null) {
            if (in_array($method, ['GET', 'HEAD'], true)) {
                $request['query'] = array_map(
                    static fn($value) => is_array($value) ? array_map('strval', $value) : (string)$value,
                    $input,
                );
            } else {
                $request['body'] = ['type' => 'json', 'content' => (object)$input];
            }
        }
        return Envelope::fromArray(['request' => $request, 'response' => self::response()]);
    }

    /**
     * 统一响应 {code, data, message, error} 的响应声明：code 为 200 时为 complete 并提取 data，
     * 其余整数 code 为 fail 并提取 code、message、error。成功与失败均可能使用 200 及 4xx、5xx 状态码。
     */
    public static function response(): array
    {
        $status = [200, ...range(400, 599)];
        return [
            'mode' => 'buffer',
            'format' => 'json',
            'cases' => [
                [
                    'http_status' => $status,
                    'schema' => ['type' => 'object', 'required' => ['code'], 'properties' => ['code' => ['const' => 200]]],
                    'result' => 'complete',
                    'output' => ['data' => 'data'],
                ],
                [
                    'http_status' => $status,
                    'schema' => ['type' => 'object', 'required' => ['code'], 'properties' => ['code' => ['type' => 'integer']]],
                    'result' => 'fail',
                    'output' => ['code' => 'code', 'message' => 'message', 'error' => 'error'],
                ],
            ],
        ];
    }

    /**
     * 发送信封并按统一响应 {code, data, message} 返回 data。
     *
     * @param Envelope $envelope 请求信封
     * @param string $target 被调方名称，用于错误信息
     * @return mixed
     */
    public static function send(Envelope $envelope, string $target, bool $preserveJsonObjects = false): mixed
    {
        return self::decode(Client::fromEnvelope($envelope)->execute(), $target, $preserveJsonObjects);
    }

    /**
     * 按统一响应声明读取命中分支：complete 返回 data；传输失败、未命中分支、fail 均抛出异常，
     * 业务失败保留对方 code、message 与机器标识 error。
     *
     * @param Response $response 按 response() 声明接收的 fetch 响应
     * @param string $target 被调方名称
     * @return mixed
     */
    public static function decode(Response $response, string $target, bool $preserveJsonObjects = false): mixed
    {
        if ($response->getErrno() !== 0) {
            throw new MicroAppException($target . ' 请求失败：' . $response->getError(), self::CODE_UNAVAILABLE);
        }
        $status = (int)$response->getInfo(CURLINFO_HTTP_CODE);
        try {
            $result = $response->getResult();
        } catch (\JsonException) {
            throw new MicroAppException($target . ' 返回非统一响应，HTTP ' . $status, 502);
        }
        if ($result === 'complete' && $preserveJsonObjects) {
            return JsonValue::forPhp($response->getOutput(assoc: false)['data']);
        }
        $output = $response->getOutput();
        return match ($result) {
            'complete' => $output['data'],
            'fail' => throw new MicroAppException(
                is_string($output['message']) ? $output['message'] : $target . ' 返回失败',
                $output['code'],
                is_string($output['error']) ? $output['error'] : null,
            ),
            default => throw new MicroAppException($target . ' 返回非统一响应，HTTP ' . $status, 502),
        };
    }

    /** 以常量时间比较接入 Key。 */
    public static function keyMatches(string $expected, mixed $given): bool
    {
        return is_string($given) && $given !== '' && hash_equals($expected, $given);
    }
}
