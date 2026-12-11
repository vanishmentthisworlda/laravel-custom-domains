<?php

namespace Vanishment\CustomDomains\Exceptions;

use RuntimeException;

/**
 * Thrown when adding the domain would create a zone (nameserver change) and the
 * caller did not pass the explicit acknowledgement. Enforced server-side.
 */
class AcknowledgementRequired extends RuntimeException
{
    public function __construct(public readonly string $apex)
    {
        parent::__construct(self::warningFor($apex));
    }

    public static function warningFor(string $apex): string
    {
        return "This moves the nameservers for {$apex}. After the change, all DNS for {$apex} "
            .'(email, other websites and subdomains) will be served by us. Review the imported records before switching.';
    }
}
