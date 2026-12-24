<?php

namespace App\Exceptions;

use Exception;

class BusinessException extends Exception
{
    /**
     * 业务异常构造函数
     * @param array $codeResponse 状态码
     * @param string $info 自定义返回信息，不为空时会替换掉codeResponse 里面的message文字信息
     */
    public function __construct(array $codeResponse, $info = '')
    {
        $code = $codeResponse[0] ?? null;
        $message = $codeResponse[1] ?? null;
        if (!is_int($code) || !is_string($message)) {
            throw new \InvalidArgumentException(
                'BusinessException expects a [int $code, string $message] pair (ResponseEnum shape); got keys: '
                . implode(',', array_map('strval', array_keys($codeResponse)))
            );
        }
        parent::__construct($info ?: $message, $code);
    }
}