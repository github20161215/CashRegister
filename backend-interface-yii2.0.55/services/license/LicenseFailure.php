<?php

declare(strict_types=1);

namespace app\services\license;

use RuntimeException;

final class LicenseFailure extends RuntimeException
{
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly array $params = []
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function params(): array
    {
        return $this->params;
    }
}
