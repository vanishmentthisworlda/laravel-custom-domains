<?php

namespace Vanishment\CustomDomains\Planning;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\Enums\DomainKind;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Exceptions\DomainRefused;
use Vanishment\CustomDomains\Models\CustomDomain;
use Vanishment\CustomDomains\Support\Hostname;

/**
 * Decides how a hostname may be added for an owner, and refuses everything else.
 * Rules (in order) are documented in docs/SPEC.md "Planning rules".
 */
class Planner
{
    public function __construct(protected Client $cloudflare) {}

    public function plan(Model $owner, string $input, ?object $actor = null): Plan
    {
        $host = Hostname::normalize($input) ?? throw new DomainRefused(Reason::InvalidHostname);
        $apex = Hostname::apex($host) ?? throw new DomainRefused(Reason::NotRegistrable);

        if ($this->isReserved($host)) {
            throw new DomainRefused(Reason::Unavailable);
        }

        $existing = CustomDomain::query()->where('hostname', $host)->first();
        if ($existing) {
            throw new DomainRefused($existing->isOwnedBy($owner) ? Reason::AlreadyAdded : Reason::Unavailable);
        }

        $operator = $this->isOperator($actor);

        // Rule 2/3: a row already manages the apex zone.
        $apexRow = CustomDomain::query()
            ->where('hostname', $apex)
            ->where('kind', DomainKind::Apex)
            ->first();

        if ($apexRow) {
            if ($apexRow->isOwnedBy($owner)) {
                if ($apexRow->status === DomainStatus::Failed && ! $apexRow->cloudflare_zone_id) {
                    throw new DomainRefused(Reason::ApexFailed);
                }

                return new Plan(Plan::TENANT_APEX, $host, $apex, parent: $apexRow);
            }

            if ($operator && $apexRow->status === DomainStatus::Active && $apexRow->cloudflare_zone_id) {
                $this->refuseIfRecordExists($apexRow->cloudflare_zone_id, $host);

                return new Plan(Plan::OPERATOR_ZONE, $host, $apex, parent: $apexRow, zoneId: $apexRow->cloudflare_zone_id);
            }

            throw new DomainRefused(Reason::Unavailable);
        }

        // Rule 4/5: the zone exists in the account but nothing here manages it.
        $zone = $this->cloudflare->findZone($apex);

        if ($zone) {
            if (! $operator) {
                throw new DomainRefused(Reason::Unavailable);
            }

            if (($zone['status'] ?? null) !== 'active') {
                throw new DomainRefused(Reason::ZoneNotActive);
            }

            $this->refuseIfRecordExists($zone['id'], $host);

            return new Plan(Plan::OPERATOR_ZONE, $host, $apex, zoneId: $zone['id']);
        }

        // Rule 6: new zone for the apex (needs acknowledgement).
        return new Plan(Plan::ZONE, $host, $apex);
    }

    public function isOperator(?object $actor): bool
    {
        return $actor !== null && Gate::forUser($actor)->allows(config('custom-domains.operator_gate', 'custom-domains.operate'));
    }

    protected function refuseIfRecordExists(string $zoneId, string $host): void
    {
        if ($this->cloudflare->recordsNamed($zoneId, $host) !== []) {
            throw new DomainRefused(Reason::RecordExists);
        }
    }

    protected function isReserved(string $host): bool
    {
        foreach ((array) config('custom-domains.reserved_hosts', []) as $reserved) {
            $reserved = Hostname::normalize($reserved);

            if ($reserved && (Hostname::isUnder($host, $reserved) || Hostname::isUnder($reserved, $host))) {
                return true;
            }
        }

        return false;
    }
}
