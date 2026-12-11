<?php

namespace Vanishment\CustomDomains\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Vanishment\CustomDomains\Models\CustomDomain;
use Vanishment\CustomDomains\Enums\Reason;

/** Fired when a domain fails; inspect $reason. */
class DomainFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(public CustomDomain $domain, public Reason $reason) {}
}
