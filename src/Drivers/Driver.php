<?php

namespace Vanishment\CustomDomains\Drivers;

use Vanishment\CustomDomains\Models\CustomDomain;

/**
 * Connects a domain whose zone is active to the app (DNS records, R2 bucket, ...).
 * Implementations must be idempotent: attach() may run again after a retry.
 */
interface Driver
{
    /** Create whatever makes the hostname reach the app. May update record_ids/meta (caller saves). */
    public function attach(CustomDomain $domain, string $zoneId): void;

    public function status(CustomDomain $domain): DriverStatus;

    /** Remove what attach() created. Must tolerate already-deleted resources. */
    public function detach(CustomDomain $domain): void;

    /** True when deleting the zone also removes what attach() created. */
    public function diesWithZone(): bool;
}
