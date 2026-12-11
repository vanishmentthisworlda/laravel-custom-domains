<?php

namespace Vanishment\CustomDomains\Cloudflare;

use RuntimeException;

class CloudflareException extends RuntimeException
{
    /**
     * @param  array<int, array{code?: int, message?: string}>  $errors
     */
    public function __construct(string $message, public readonly int $status = 0, public readonly array $errors = [])
    {
        parent::__construct($message, $status);
    }

    public function hasCode(int ...$codes): bool
    {
        foreach ($this->errors as $error) {
            if (in_array((int) ($error['code'] ?? 0), $codes, true)) {
                return true;
            }
        }

        return false;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }
}
