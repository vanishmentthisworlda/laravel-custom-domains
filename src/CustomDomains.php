<?php

namespace Vanishment\CustomDomains;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\Cloudflare\CloudflareException;
use Vanishment\CustomDomains\Drivers\ServesRequestedHostsOnly;
use Vanishment\CustomDomains\Enums\DomainKind;
use Vanishment\CustomDomains\Enums\DomainMode;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Exceptions\AcknowledgementRequired;
use Vanishment\CustomDomains\Exceptions\DomainRefused;
use Vanishment\CustomDomains\Jobs\CheckDomain;
use Vanishment\CustomDomains\Jobs\ProvisionZone;
use Vanishment\CustomDomains\Jobs\ReleaseRemote;
use Vanishment\CustomDomains\Models\CustomDomain;
use Vanishment\CustomDomains\Planning\Plan;
use Vanishment\CustomDomains\Planning\Planner;
use Vanishment\CustomDomains\Support\Hostname;


/**
 * Public API of the package. Apps call these; everything else is internal.
 */
class CustomDomains
{
    public function __construct(
        protected Planner $planner,
        protected Lifecycle $lifecycle,
        protected DriverManager $drivers,
        protected Resolver $resolver,
        protected Client $cloudflare,
    ) {}

    /** What would happen if this hostname were added. Show the warning to the user when needs_acknowledgement. */
    public function preview(Model $owner, string $hostname, ?object $actor = null): Plan
    {
        return $this->planner->plan($owner, $hostname, $actor);
    }

    /**
     * Add a hostname for an owner. Throws DomainRefused, or AcknowledgementRequired when a zone
     * (nameserver change) would be created without $acknowledgeNameserverChange.
     */
    public function add(Model $owner, string $hostname, ?object $actor = null, bool $acknowledgeNameserverChange = false, ?string $driver = null): CustomDomain
    {
        $plan = $this->planner->plan($owner, $hostname, $actor);

        if ($plan->needsAcknowledgement() && ! $acknowledgeNameserverChange) {
            throw new AcknowledgementRequired($plan->apex);
        }

        $driver ??= (string) config('custom-domains.driver', 'origin');
        $this->drivers->driver($driver);   // fail fast on unknown driver

        try {
            [$domain, $jobs] = DB::transaction(fn () => $this->createRows($owner, $plan, $driver, $actor));
        } catch (UniqueConstraintViolationException) {
            throw new DomainRefused(Reason::Unavailable);   // lost a race for the same hostname
        }

        foreach ($jobs as $job) {
            dispatch($job);
        }

        return $domain->fresh();
    }

    /** @return array{0: CustomDomain, 1: array<int, object>} */
    protected function createRows(Model $owner, Plan $plan, string $driver, ?object $actor): array
    {
        $base = [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'apex' => $plan->apex,
            'driver' => $driver,
            'status' => DomainStatus::Pending,
        ];

        if ($plan->action === Plan::ZONE) {
            $zoneOnly = $plan->kind() !== DomainKind::Apex
                && $this->drivers->driver($driver) instanceof ServesRequestedHostsOnly;

            $apexRow = CustomDomain::query()->create(array_merge($base, [
                'hostname' => $plan->apex,
                'kind' => DomainKind::Apex,
                'mode' => DomainMode::Zone,
                'nameservers_acknowledged_at' => now(),
                // Only created to hold the zone for the subdomain: never attached.
                'meta' => $zoneOnly ? ['zone_only' => true] : null,
            ]));

            if ($plan->kind() === DomainKind::Apex) {
                return [$apexRow, [new ProvisionZone($apexRow)]];
            }

            $child = CustomDomain::query()->create(array_merge($base, [
                'hostname' => $plan->hostname,
                'kind' => DomainKind::Subdomain,
                'mode' => DomainMode::Record,
                'parent_id' => $apexRow->getKey(),
                'status' => DomainStatus::AwaitingNameservers,
                'status_reason' => Reason::WaitingForApex,
            ]));

            return [$child, [new ProvisionZone($apexRow)]];
        }

        $row = CustomDomain::query()->create(array_merge($base, [
            'hostname' => $plan->hostname,
            'kind' => DomainKind::Subdomain,
            'mode' => DomainMode::Record,
            'via_operator' => $plan->action === Plan::OPERATOR_ZONE,
            'parent_id' => $plan->parent?->getKey(),
            'cloudflare_zone_id' => $plan->parent ? null : $plan->zoneId,
        ]));

        return [$row, [new CheckDomain($row)]];
    }

    /** Rate-limited "check now" for the UI. Returns false when throttled. */
    public function checkNow(CustomDomain $domain): bool
    {
        $key = 'custom-domains:check-now:'.$domain->getKey();
        $max = (int) config('custom-domains.check_now.max_attempts', 3);

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }

        RateLimiter::hit($key, (int) config('custom-domains.check_now.decay_seconds', 60));

        $zoneOwner = $domain->ownsZone() ? $domain : $domain->parent;
        if ($zoneOwner?->ownsZone() && $zoneOwner->cloudflare_zone_id && $zoneOwner->status === DomainStatus::AwaitingNameservers) {
            try {
                $this->cloudflare->requestActivationCheck($zoneOwner->cloudflare_zone_id);
            } catch (CloudflareException) {
                // Cloudflare rate-limits activation checks; the status check below still runs.
            }
        }

        $this->lifecycle->check($zoneOwner && $zoneOwner->ownsZone() ? $zoneOwner : $domain);

        if ($zoneOwner && $zoneOwner->isNot($domain)) {
            $this->lifecycle->check($domain);
        }

        return true;
    }

    /** Retry a failed domain from the start (keeps an existing zone). */
    public function retry(CustomDomain $domain): CustomDomain
    {
        if ($domain->status !== DomainStatus::Failed) {
            throw new InvalidArgumentException('Only failed domains can be retried.');
        }

        $domain->forceFill([
            'status' => DomainStatus::Pending,
            'status_reason' => null,
            'failed_at' => null,
            'delegation_lost_at' => null,
            'zone_requested_at' => $domain->cloudflare_zone_id ? $domain->zone_requested_at : null,
        ])->save();

        dispatch($domain->ownsZone() ? new ProvisionZone($domain) : new CheckDomain($domain));

        return $domain;
    }

    /** The tenant confirmed (in the DNS review) that same-name records may be replaced. */
    public function replaceConflictingRecords(CustomDomain $domain): CustomDomain
    {
        $domain->forceFill(['replace_existing' => true])->save();

        return $domain->status === DomainStatus::Failed ? $this->retry($domain) : $domain;
    }

    /** Remove a domain (and, for an apex, its subdomains and zone). */
    public function remove(CustomDomain $domain): void
    {
        $children = $domain->children()->get();

        if ($children->contains(fn (CustomDomain $child) => ! $child->sameOwnerAs($domain))) {
            throw new DomainRefused(Reason::HasForeignSubdomains);
        }

        $deleteZone = $domain->ownsZone() && $domain->cloudflare_zone_id !== null;

        $snapshots = $children
            ->map(fn (CustomDomain $child) => ['attributes' => $child->getAttributes(), 'delete_zone' => false])
            // Records inside a zone we're about to delete die with it; only non-zone resources need detaching.
            ->filter(fn ($s) => ! $deleteZone || ! $this->drivers->driver($s['attributes']['driver'])->diesWithZone())
            ->values()
            ->push(['attributes' => $domain->getAttributes(), 'delete_zone' => $deleteZone])
            ->all();

        DB::transaction(function () use ($domain, $children) {
            $children->each->delete();
            $domain->delete();
        });

        dispatch(new ReleaseRemote($snapshots));
    }

    /** Records Cloudflare's DNS scan found for the zone (apex rows only). Cached on the row. */
    public function scannedRecords(CustomDomain $domain): array
    {
        if (! $domain->ownsZone() || ! $domain->cloudflare_zone_id) {
            return [];
        }

        $records = $this->cloudflare->scannedRecords($domain->cloudflare_zone_id);
        $domain->forceFill(['scanned_records' => $records])->save();

        return $records;
    }

    /** Accept (import) or reject scanned records by id. */
    public function reviewScannedRecords(CustomDomain $domain, array $acceptIds, array $rejectIds = []): void
    {
        if (! $domain->ownsZone() || ! $domain->cloudflare_zone_id) {
            throw new InvalidArgumentException('Only zone-owning domains have scanned records.');
        }

        $scanned = collect($domain->scanned_records ?: $this->scannedRecords($domain))->keyBy('id');
        $accepts = $scanned->only($acceptIds)->values()->all();

        $this->cloudflare->reviewScannedRecords($domain->cloudflare_zone_id, $accepts, $rejectIds);

        $domain->forceFill([
            'scanned_records' => $scanned->except([...$acceptIds, ...$rejectIds])->values()->all(),
        ])->save();
    }

    /**
     * Import an existing domain without touching Cloudflare (migrating an app onto the package).
     *
     * @param  array<string, mixed>  $attributes  hostname, status, cloudflare_zone_id, nameservers, record_ids, ...
     */
    public function adopt(Model $owner, array $attributes): CustomDomain
    {
        $hostname = Hostname::normalize($attributes['hostname'] ?? null) ?? throw new DomainRefused(Reason::InvalidHostname);
        $apex = $attributes['apex'] ?? Hostname::apex($hostname) ?? throw new DomainRefused(Reason::NotRegistrable);
        $kind = $hostname === $apex ? DomainKind::Apex : DomainKind::Subdomain;

        return CustomDomain::query()->create(array_merge([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'apex' => $apex,
            'kind' => $kind,
            // Only an apex whose zone the package requested (nameservers handed out, or a
            // zone request timestamp) is a zone we may delete. An apex adopted without
            // either sits on someone else's zone, usually the operator's.
            'mode' => $kind === DomainKind::Apex && (! empty($attributes['nameservers']) || ! empty($attributes['zone_requested_at']))
                ? DomainMode::Zone
                : DomainMode::Record,
            'driver' => (string) config('custom-domains.driver', 'origin'),
            'status' => DomainStatus::Active,
            'activated_at' => now(),
        ], $attributes, ['hostname' => $hostname]));
    }

    public function ownerFor(?string $host): ?Model
    {
        return $this->resolver->ownerFor($host);
    }

    public function domainFor(?string $host): ?CustomDomain
    {
        return $this->resolver->domainFor($host);
    }

    public function isOperator(?object $actor): bool
    {
        return $this->planner->isOperator($actor);
    }

    public function extend(string $driver, Closure $factory): void
    {
        $this->drivers->extend($driver, $factory);
    }

    public function resolveR2BucketUsing(Closure $resolver): void
    {
        $this->drivers->resolveR2BucketUsing($resolver);
    }
}
