<?php

namespace pms\helper\microApp;

use RuntimeException;

/**
 * 微服务登记、声明、调用失败；业务失败时 code 为微服务响应的 code，error 为响应中的机器标识。
 */
class MicroAppException extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, public readonly ?string $error = null)
    {
        parent::__construct($message, $code);
    }
}
