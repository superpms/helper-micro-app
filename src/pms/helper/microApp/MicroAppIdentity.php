<?php

namespace pms\helper\microApp;

/**
 * 网关鉴权后转交微服务的用户身份。
 * tenant_type 为登录终端，tenant_uuid 为登录主体 UUID；userinfo、auth 保持宿主令牌原样，authority 为生效权限。
 */
final class MicroAppIdentity
{
    /**
     * @param string $terminal 登录终端
     * @param string $tenantType 业务端类型
     * @param string $tenantUuid 业务端主体 UUID
     * @param array $userinfo 宿主令牌中的用户信息
     * @param list<string> $authority 生效权限，含 * 表示全部
     * @param array $auth 宿主令牌核验后的完整认证数据
     */
    public function __construct(
        public readonly string $terminal,
        public readonly string $tenantType,
        public readonly string $tenantUuid,
        public readonly array $userinfo,
        public readonly array $authority,
        public readonly array $auth,
    ) {
    }

    /** 编码为身份请求头。 */
    public function encode(): string
    {
        $json = json_encode([
            'terminal' => $this->terminal,
            'tenant_type' => $this->tenantType,
            'tenant_uuid' => $this->tenantUuid,
            'userinfo' => (object)$this->userinfo,
            'authority' => $this->authority,
            'auth' => (object)$this->auth,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** 解析身份请求头，格式错误时抛出异常。 */
    public static function decode(string $header): self
    {
        $json = base64_decode(strtr($header, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || !is_string($data['terminal'] ?? null) || !is_string($data['tenant_type'] ?? null)
            || !is_string($data['tenant_uuid'] ?? null) || !is_array($data['userinfo'] ?? null)
            || !is_array($data['authority'] ?? null) || !is_array($data['auth'] ?? null)) {
            throw new MicroAppException('微服务身份请求头格式无效', 401);
        }
        return new self($data['terminal'], $data['tenant_type'], $data['tenant_uuid'], $data['userinfo'], $data['authority'], $data['auth']);
    }
}
