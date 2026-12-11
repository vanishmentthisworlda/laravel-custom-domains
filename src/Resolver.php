<?php

namespace Vanishment\CustomDomains;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Vanishment\CustomDomains\Models\CustomDomain;
use Vanishment\CustomDomains\Support\Hostname;

/** Maps an incoming request host to the model that owns it. */
class Resolver
{
    public function ownerFor(?string $host): ?Model
    {
        $domain = $this->domainFor($host);

        return $domain?->owner;
    }

    public function domainFor(?string $host): ?CustomDomain
    {
        $host = Hostname::normalize($host);

        if ($host === null) {
            return null;
        }

        $id = $this->cache()->remember($this->key($host), (int) config('custom-domains.resolver.cache_ttl', 300), function () use ($host) {
            $domain = CustomDomain::query()->where('hostname', $host)->first();

            // Cache a miss as false so unknown hosts don't hit the DB every request.
            return $domain?->isServing() ? $domain->getKey() : false;
        });

        if (! $id) {
            return null;
        }

        $domain = CustomDomain::query()->find($id);

        return $domain?->isServing() ? $domain : null;
    }

    public function forget(string $host): void
    {
        $this->cache()->forget($this->key($host));
    }

    protected function key(string $host): string
    {
        return 'custom-domains:host:'.$host;
    }

    protected function cache(): Repository
    {
        return Cache::store(config('custom-domains.resolver.cache_store'));
    }
}
