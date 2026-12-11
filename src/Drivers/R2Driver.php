<?php

namespace Vanishment\CustomDomains\Drivers;

use Closure;
use RuntimeException;
use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\Cloudflare\CloudflareException;
use Vanishment\CustomDomains\Models\CustomDomain;

/**
 * Serves the hostname from an R2 bucket via an R2 custom domain. Live only once
 * Cloudflare reports both ownership and SSL active.
 */
class R2Driver implements Driver, ServesRequestedHostsOnly
{
    public function __construct(protected Client $cloudflare, protected Closure $bucketResolver) {}

    public function attach(CustomDomain $domain, string $zoneId): void
    {
        if (isset($domain->meta['bucket'])) {
            return;   // already attached; status() reports progress
        }

        $bucket = ($this->bucketResolver)($domain);

        if (! is_string($bucket) || $bucket === '') {
            throw new RuntimeException('R2 bucket resolver returned no bucket for '.$domain->hostname);
        }

        try {
            $this->cloudflare->attachR2Domain($bucket, $domain->hostname, $zoneId);
        } catch (CloudflareException $e) {
            if ($e->status !== 409) {   // already attached: fine, idempotent
                throw $e;
            }
        }

        $domain->meta = array_merge($domain->meta ?? [], ['bucket' => $bucket, 'zone_id' => $zoneId]);
    }

    public function status(CustomDomain $domain): DriverStatus
    {
        $bucket = $domain->meta['bucket'] ?? null;

        if (! $bucket) {
            return DriverStatus::Pending;
        }

        $result = $this->cloudflare->r2Domain($bucket, $domain->hostname);
        $ownership = $result['status']['ownership'] ?? null;
        $ssl = $result['status']['ssl'] ?? null;

        if (in_array($ownership, ['error', 'blocked', 'deactivated'], true) || in_array($ssl, ['error', 'deactivated'], true)) {
            return DriverStatus::Error;
        }

        return $ownership === 'active' && $ssl === 'active' ? DriverStatus::Live : DriverStatus::Pending;
    }

    public function detach(CustomDomain $domain): void
    {
        if ($bucket = $domain->meta['bucket'] ?? null) {
            $this->cloudflare->detachR2Domain($bucket, $domain->hostname);
        }
    }

    public function diesWithZone(): bool
    {
        return false;   // the custom domain lives on the bucket, not in the zone
    }
}
