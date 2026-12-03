<?php

namespace App\Services\Opay\Exceptions;

use Throwable;

class OpayApiException extends OpayException
{
    public function __construct(
        string $message,
        public readonly ?string $opayCode = null,
        public readonly ?string $opayMessage = null,
        public readonly ?array $rawResponse = null,
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function isRateLimitOrTransient(): bool
    {
        if ($this->getCode() === 429 || ($this->getCode() >= 500 && $this->getCode() < 600)) {
            return true;
        }

        return in_array($this->opayCode, ['00003', '10000', '429'], true);
    }
}
