<?php

namespace Vanishment\CustomDomains\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vanishment\CustomDomains\Resolver;

/**
 * Binds the owner of the request host. Usage: ->middleware('custom-domains') or 'custom-domains:required'
 * (404 for hosts that are not a serving custom domain).
 *
 * Access: $request->attributes->get('custom_domain_owner') or app('custom-domains.owner').
 */
class ResolveCustomDomainOwner
{
    public function __construct(protected Resolver $resolver) {}

    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $domain = $this->resolver->domainFor($request->getHost());

        if (! $domain && $mode === 'required') {
            abort(404);
        }

        if ($domain) {
            $request->attributes->set('custom_domain', $domain);
            $request->attributes->set('custom_domain_owner', $domain->owner);
            app()->instance('custom-domains.owner', $domain->owner);
        }

        return $next($request);
    }
}
