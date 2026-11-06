<?php

declare(strict_types=1);

namespace app\services\order;

/**
 * 订单冲减领域异常：携带业务错误码与 HTTP 状态，供 action 转成统一响应。
 */
final class ReversalException extends \RuntimeException
{
    /** @var string */
    private $errorCode;
    /** @var int */
    private $httpStatus;
    /** @var array */
    private $detail;

    public function __construct(string $errorCode, string $message, int $httpStatus = 400, array $detail = [])
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->detail = $detail;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function detail(): array
    {
        return $this->detail;
    }
}
