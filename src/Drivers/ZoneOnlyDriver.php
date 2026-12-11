<?php

namespace Vanishment\CustomDomains\Drivers;

use Vanishment\CustomDomains\Models\CustomDomain;

/**
 * Used by Lifecycle for apex rows marked `meta.zone_only` (see ServesRequestedHostsOnly):
 * the row is live as soon as its zone is, and attaches nothing.
 */
class ZoneOnlyDriver implements Driver
{
    public function attach(CustomDomain $domain, string $zoneId): void {}

    public function status(CustomDomain $domain): DriverStatus
    {
        return DriverStatus::Live;
    }

    public function detach(CustomDomain $domain): void {}

    public function diesWithZone(): bool
    {
        return true;
    }
}
