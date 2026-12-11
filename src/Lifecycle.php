<?php

namespace Vanishment\CustomDomains;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;
use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\Cloudflare\CloudflareException;
use Vanishment\CustomDomains\Drivers\DriverStatus;
use Vanishment\CustomDomains\Enums\DomainMode;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Events\DomainActivated;
use Vanishment\CustomDomains\Events\DomainDelegationLost;
use Vanishment\CustomDomains\Events\DomainFailed;
use Vanishment\CustomDomains\Exceptions\RecordConflict;
use Vanishment\CustomDomains\Models\CustomDomain;

/**
 * Every status transition lives here. Jobs and actions call into it.
 */
class Lifecycle
{
    public function __construct(protected Client $cloudflare, protected DriverManager $drivers) {}

    // ---- Zone provisioning ----------------------------------------------------

    public function provision(CustomDomain $domain): void
    {
        if (! $domain->ownsZone() || $domain->status === DomainStatus::Failed) {
            return;
        }

        if (! $domain->cloudflare_zone_id) {
            $zone = $this->createOrAdoptZone($domain);
            if ($zone === null) {
                return;   // failed with a reason
            }

            $domain->forceFill([
                'cloudflare_zone_id' => $zone['id'],
                'nameservers' => $zone['name_servers'] ?? [],
            ])->save();

            $this->soft(fn () => $this->cloudflare->setSslMode($zone['id'], (string) config('custom-domains.ssl_mode', 'full')), $domain, 'ssl');
            $this->soft(fn () => $this->cloudflare->triggerDnsScan($zone['id']), $domain, 'dns scan');
        }

        $this->transition($domain, DomainStatus::AwaitingNameservers, null);
        $this->check($domain);
    }

    protected function createOrAdoptZone(CustomDomain $domain): ?array
    {
        $existing = $this->cloudflare->findZone($domain->apex);

        if ($existing) {
            // A retried job may find the zone it created before crashing: adopt only that one.
            $createdOn = isset($existing['created_on']) ? Carbon::parse($existing['created_on']) : null;
            if ($domain->zone_requested_at && $createdOn && $createdOn->gte($domain->zone_requested_at->copy()->subMinutes(5))) {
                return $existing;
            }

            $this->fail($domain, Reason::CloudflareError, releaseZone: false);
            Log::warning("custom-domains: zone {$domain->apex} already exists in the account but is not managed here.");

            return null;
        }

        if (! $domain->zone_requested_at) {
            $domain->forceFill(['zone_requested_at' => now()])->save();
        }

        try {
            return $this->cloudflare->createZone($domain->apex);
        } catch (CloudflareException $e) {
            if ($e->hasCode(Client::CODE_ZONE_ALREADY_EXISTS)) {
                $this->fail($domain, Reason::InAnotherAccount, releaseZone: false);

                return null;
            }

            throw $e;
        }
    }

    // ---- Status checks -----------------------------------------------------------

    public function check(CustomDomain $domain): void
    {
        $domain->refresh();

        if ($domain->status === DomainStatus::Failed) {
            return;
        }

        $domain->forceFill(['last_checked_at' => now()])->saveQuietly();

        if ($domain->parent_id) {
            $this->checkChild($domain);

            return;
        }

        $zoneId = $domain->cloudflare_zone_id;
        if (! $zoneId) {
            return;   // provisioning not done yet
        }

        try {
            $zone = $this->cloudflare->getZone($zoneId);
        } catch (CloudflareException $e) {
            if ($e->isNotFound()) {
                $this->fail($domain, Reason::ZoneDeleted, releaseZone: false);

                return;
            }
            throw $e;
        }

        $zoneStatus = $zone['status'] ?? 'pending';

        if ($zoneStatus === 'active') {
            $this->activate($domain, $zoneId);

            return;
        }

        if ($zoneStatus === 'deleted') {
            $this->fail($domain, Reason::ZoneDeleted, releaseZone: false);

            return;
        }

        // Not active.
        if (in_array($domain->status, [DomainStatus::Active, DomainStatus::DelegationLost], true)) {
            $this->loseDelegation($domain);

            return;
        }

        if ($domain->ownsZone() && $this->windowExpired($domain)) {
            $this->fail($domain, Reason::DelegationWindowExpired, releaseZone: true);
        }
    }

    protected function checkChild(CustomDomain $domain): void
    {
        $parent = $domain->parent;

        if (! $parent || ($parent->status === DomainStatus::Failed && ! $this->zoneStillLive($parent))) {
            $this->fail($domain, Reason::ParentFailed, releaseZone: false);

            return;
        }

        if ($this->zoneStillLive($parent)) {
            $this->activate($domain, $parent->cloudflare_zone_id);

            return;
        }

        if ($parent->status === DomainStatus::DelegationLost) {
            if ($domain->status === DomainStatus::Active || $domain->status === DomainStatus::DelegationLost) {
                $this->loseDelegation($domain, $parent->delegation_lost_at);
            }

            return;
        }

        $this->transition($domain, DomainStatus::AwaitingNameservers, Reason::WaitingForApex);
    }

    /** The parent's zone works even if the parent's own records failed (e.g. a record conflict on the apex). */
    protected function zoneStillLive(CustomDomain $parent): bool
    {
        return $parent->cloudflare_zone_id !== null && (
            $parent->status === DomainStatus::Active
            || ($parent->status === DomainStatus::Failed && in_array($parent->status_reason, [Reason::RecordConflict, Reason::DriverError], true))
        );
    }

    protected function windowExpired(CustomDomain $domain): bool
    {
        $since = $domain->zone_requested_at ?? $domain->created_at;

        return $since !== null && $since->lt(now()->subHours((int) config('custom-domains.delegation_window_hours', 48)));
    }

    // ---- Transitions ---------------------------------------------------------------

    protected function activate(CustomDomain $domain, string $zoneId): void
    {
        $wasActive = $domain->status === DomainStatus::Active;
        $driver = $this->drivers->driver($domain->driver);

        if ($domain->meta['zone_only'] ?? false) {
            $driver = new Drivers\ZoneOnlyDriver;   // carries the zone; nothing to attach
        }

        try {
            if (! $wasActive) {
                $driver->attach($domain, $zoneId);   // idempotent
                $domain->save();
            }
            $driverStatus = $driver->status($domain);
        } catch (RecordConflict) {
            $this->fail($domain, Reason::RecordConflict, releaseZone: false);

            return;
        } catch (CloudflareException $e) {
            Log::warning("custom-domains: attach failed for {$domain->hostname}: {$e->getMessage()}");
            $this->fail($domain, Reason::DriverError, releaseZone: false);

            return;
        }

        if ($driverStatus === DriverStatus::Error) {
            $this->fail($domain, Reason::DriverError, releaseZone: false);

            return;
        }

        if ($driverStatus === DriverStatus::Pending) {
            $this->transition($domain, DomainStatus::AwaitingNameservers, Reason::Attaching);

            return;
        }

        if ($wasActive) {
            return;
        }

        $domain->forceFill([
            'status' => DomainStatus::Active,
            'status_reason' => null,
            'delegation_lost_at' => null,
            'activated_at' => $domain->activated_at ?? now(),
        ])->save();

        DomainActivated::dispatch($domain);

        $this->cascadeToChildren($domain);
    }

    protected function loseDelegation(CustomDomain $domain, ?Carbon $since = null): void
    {
        if ($domain->status !== DomainStatus::DelegationLost) {
            $domain->forceFill([
                'status' => DomainStatus::DelegationLost,
                'status_reason' => Reason::DelegationLost,
                'delegation_lost_at' => $since ?? now(),
            ])->save();

            DomainDelegationLost::dispatch($domain);
            $this->cascadeToChildren($domain);

            return;
        }

        if (! $domain->isServing()) {
            $this->fail($domain, Reason::DelegationLost, releaseZone: $domain->ownsZone());
        }
    }

    public function fail(CustomDomain $domain, Reason $reason, bool $releaseZone): void
    {
        if ($releaseZone && $domain->ownsZone() && $domain->cloudflare_zone_id) {
            $this->detachNonZoneResources($domain);
            $this->soft(fn () => $this->cloudflare->deleteZone($domain->cloudflare_zone_id), $domain, 'release zone');
            $domain->forceFill(['cloudflare_zone_id' => null, 'nameservers' => null, 'record_ids' => null]);
        }

        $domain->forceFill([
            'status' => DomainStatus::Failed,
            'status_reason' => $reason,
            'failed_at' => now(),
        ])->save();

        DomainFailed::dispatch($domain, $reason);

        // Only zone-level failures take the subdomains down; a record conflict on the apex doesn't.
        if (in_array($reason, [Reason::RecordConflict, Reason::DriverError], true) && $domain->cloudflare_zone_id) {
            $this->cascadeToChildren($domain);

            return;
        }

        foreach ($domain->children()->get() as $child) {
            if ($child->status !== DomainStatus::Failed) {
                if ($releaseZone) {
                    $this->detachNonZoneResources($child);
                    $child->record_ids = null;
                }
                $this->fail($child, Reason::ParentFailed, releaseZone: false);
            }
        }
    }

    protected function cascadeToChildren(CustomDomain $domain): void
    {
        foreach ($domain->children()->get() as $child) {
            $this->check($child);
        }
    }

    protected function transition(CustomDomain $domain, DomainStatus $status, ?Reason $reason): void
    {
        if ($domain->status !== $status || $domain->status_reason !== $reason) {
            $domain->forceFill(['status' => $status, 'status_reason' => $reason])->save();
        }
    }

    /** Resources that survive a zone deletion (e.g. R2 custom domains) must be detached explicitly. */
    public function detachNonZoneResources(CustomDomain $domain): void
    {
        $driver = $this->drivers->driver($domain->driver);

        if (! $driver->diesWithZone()) {
            $this->soft(fn () => $driver->detach($domain), $domain, 'detach');
        }
    }

    protected function soft(callable $call, CustomDomain $domain, string $what): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            Log::warning("custom-domains: {$what} failed for {$domain->hostname}: {$e->getMessage()}");
        }
    }
}
