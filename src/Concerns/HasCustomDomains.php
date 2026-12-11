<?php

namespace Vanishment\CustomDomains\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Vanishment\CustomDomains\CustomDomains;
use Vanishment\CustomDomains\Models\CustomDomain;

/**
 * Add to any tenant model (Brand, Tenant, Workspace...).
 *
 * @mixin Model
 */
trait HasCustomDomains
{
    public function customDomains(): MorphMany
    {
        return $this->morphMany(CustomDomain::class, 'owner');
    }

    public function addCustomDomain(string $hostname, ?object $actor = null, bool $acknowledgeNameserverChange = false): CustomDomain
    {
        return app(CustomDomains::class)->add($this, $hostname, $actor, $acknowledgeNameserverChange);
    }
}
