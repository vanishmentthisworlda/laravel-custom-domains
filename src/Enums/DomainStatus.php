<?php

namespace Vanishment\CustomDomains\Enums;

enum DomainStatus: string
{
    case Pending = 'pending';
    case AwaitingNameservers = 'awaiting_nameservers';
    case Active = 'active';
    case DelegationLost = 'delegation_lost';
    case Failed = 'failed';

    /** Statuses the scheduled check keeps an eye on. */
    public static function watched(): array
    {
        return [self::Pending, self::AwaitingNameservers, self::Active, self::DelegationLost];
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Setting up',
            self::AwaitingNameservers => 'Waiting for nameservers',
            self::Active => 'Connected',
            self::DelegationLost => 'Nameservers changed',
            self::Failed => 'Failed',
        };
    }
}
