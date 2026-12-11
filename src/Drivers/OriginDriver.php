<?php

namespace Vanishment\CustomDomains\Drivers;

use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\Enums\DomainKind;
use Vanishment\CustomDomains\Exceptions\RecordConflict;
use Vanishment\CustomDomains\Models\CustomDomain;

/**
 * Points the hostname (and www.<apex> for apexes, if enabled) at the app origin
 * with proxied records, so the origin IP stays hidden behind Cloudflare.
 */
class OriginDriver implements Driver
{
    private const ROUTABLE_TYPES = ['A', 'AAAA', 'CNAME'];

    public function __construct(protected Client $cloudflare, protected array $config) {}

    public function attach(CustomDomain $domain, string $zoneId): void
    {
        $ours = $domain->record_ids ?? [];
        $names = [$domain->hostname];

        if ($domain->kind === DomainKind::Apex && filter_var($this->config['www'] ?? true, FILTER_VALIDATE_BOOL)) {
            $names[] = 'www.'.$domain->hostname;
        }

        // One lookup per name; check every name for conflicts first so we never half-apply.
        $conflicts = [];
        $stillOurs = [];
        foreach ($names as $name) {
            foreach ($this->cloudflare->recordsNamed($zoneId, $name) as $record) {
                if (in_array($record['id'], $ours, true)) {
                    $stillOurs[$name][] = $record['id'];
                } elseif (in_array($record['type'] ?? '', self::ROUTABLE_TYPES, true)) {
                    $conflicts[$name][] = $record;
                }
            }
        }

        if ($conflicts !== [] && ! $domain->replace_existing) {
            throw new RecordConflict('Existing records for: '.implode(', ', array_keys($conflicts)));
        }

        foreach ($conflicts as $records) {
            foreach ($records as $record) {
                $this->cloudflare->deleteRecord($zoneId, $record['id']);
            }
        }

        $ours = array_merge([], ...array_values($stillOurs));

        foreach ($names as $name) {
            if (! empty($stillOurs[$name])) {
                continue;
            }
            foreach ($this->recordsFor($name, $domain) as $record) {
                $ours[] = $this->cloudflare->createRecord($zoneId, $record)['id'];
            }
        }

        $domain->record_ids = array_values(array_unique($ours));
        $domain->meta = array_merge($domain->meta ?? [], ['zone_id' => $zoneId]);
    }

    public function status(CustomDomain $domain): DriverStatus
    {
        return $domain->record_ids ? DriverStatus::Live : DriverStatus::Pending;
    }

    public function detach(CustomDomain $domain): void
    {
        $zoneId = $domain->meta['zone_id'] ?? $domain->cloudflare_zone_id;

        if (! $zoneId) {
            return;
        }

        foreach ($domain->record_ids ?? [] as $id) {
            $this->cloudflare->deleteRecord($zoneId, $id);
        }

        $domain->record_ids = [];
    }

    public function diesWithZone(): bool
    {
        return true;
    }

    /** @return array<int, array<string, mixed>> */
    protected function recordsFor(string $name, CustomDomain $domain): array
    {
        $base = ['name' => $name, 'proxied' => true, 'ttl' => 1, 'comment' => 'custom-domains:'.$domain->getKey()];

        if (filled($this->config['cname'] ?? null)) {
            return [$base + ['type' => 'CNAME', 'content' => $this->config['cname']]];
        }

        $records = [];
        if (filled($this->config['ipv4'] ?? null)) {
            $records[] = $base + ['type' => 'A', 'content' => $this->config['ipv4']];
        }
        if (filled($this->config['ipv6'] ?? null)) {
            $records[] = $base + ['type' => 'AAAA', 'content' => $this->config['ipv6']];
        }

        if ($records === []) {
            throw new \RuntimeException('Origin driver needs custom-domains.drivers.origin.ipv4, ipv6 or cname.');
        }

        return $records;
    }
}
