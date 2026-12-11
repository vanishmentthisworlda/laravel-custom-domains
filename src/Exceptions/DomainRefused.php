<?php

namespace Vanishment\CustomDomains\Exceptions;

use RuntimeException;
use Vanishment\CustomDomains\Enums\Reason;

class DomainRefused extends RuntimeException
{
    public function __construct(public readonly Reason $reason, ?string $message = null)
    {
        parent::__construct($message ?? $reason->message());
    }
}
