<?php

namespace Vanishment\CustomDomains\Planning;

use Vanishment\CustomDomains\Enums\DomainKind;
use Vanishment\CustomDomains\Exceptions\AcknowledgementRequired;
use Vanishment\CustomDomains\Models\CustomDomain;

/** What adding a hostname would do. Produced by the Planner; refusals are thrown instead. */
final class Plan
{
    public const ZONE = 'zone';                     // create a zone for the apex (nameserver change)

    public const TENANT_APEX = 'tenant_apex';       // one record under the owner's own apex zone

    public const OPERATOR_ZONE = 'operator_zone';   // one record under an active zone (operator only)

    public function __construct(
        public readonly string $action,
        public readonly string $hostname,
        public readonly string $apex,
        public readonly ?CustomDomain $parent = null,
        public readonly ?string $zoneId = null,
    ) {}

    public function kind(): DomainKind
    {
        return $this->hostname === $this->apex ? DomainKind::Apex : DomainKind::Subdomain;
    }

    public function needsAcknowledgement(): bool
    {
        return $this->action === self::ZONE;
    }

    public function warning(): ?string
    {
        return $this->needsAcknowledgement() ? AcknowledgementRequired::warningFor($this->apex) : null;
    }

    public function toArray(): array
    {
        return [
            'action' => $this->action,
            'hostname' => $this->hostname,
            'apex' => $this->apex,
            'kind' => $this->kind()->value,
            'needs_acknowledgement' => $this->needsAcknowledgement(),
            'warning' => $this->warning(),
        ];
    }
}
