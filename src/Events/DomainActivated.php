<?php

namespace Vanishment\CustomDomains\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Vanishment\CustomDomains\Models\CustomDomain;

/** Fired when a domain becomes active, including recovery after delegation loss. */
class DomainActivated
{
    use Dispatchable, SerializesModels;

    public function __construct(public CustomDomain $domain) {}
}
