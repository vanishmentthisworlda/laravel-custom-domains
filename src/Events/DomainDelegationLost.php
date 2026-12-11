<?php

namespace Vanishment\CustomDomains\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Vanishment\CustomDomains\Models\CustomDomain;

/** Fired when an active domain's nameservers stop pointing at us (grace period starts). */
class DomainDelegationLost
{
    use Dispatchable, SerializesModels;

    public function __construct(public CustomDomain $domain) {}
}
