# Changelog

## v0.2.1
- Released under the MIT license and published on Packagist: `composer require vanishmentthisworlda/laravel-custom-domains` needs no repository entry or token.

## v0.2.0
- Fix (r2): adding a subdomain through the zone flow attached the **apex** to the bucket as well, taking over the tenant's own site. The apex row now only carries the zone (`meta.zone_only`). New marker interface `Drivers\ServesRequestedHostsOnly` (implemented by `R2Driver`) lets custom drivers opt in; `origin` is unchanged.
- Fix: a subdomain whose driver was still connecting (R2 SSL pending) under an already-active apex was never checked again and stayed `attaching`. `custom-domains:check` now also polls those children.

## v0.1.2
- Fix: `adopt()` gave every apex `mode=zone`, so removing an adopted apex that sits on the operator's own zone deleted that zone (invariant 2). An apex is now `zone` only when adopted with `nameservers` or `zone_requested_at`; otherwise `record`. USAGE lists every `adopt()` attribute, including `mode`, `via_operator` and the operator-zone recipe.

## v0.1.1
- Docs for agents: `AGENTS.md`, `docs/USAGE.md`, `docs/ARCHITECTURE.md`, a Boost skill, and a docs-coverage test.

## v0.1.0
- Initial release: zone delegation, operator zones, origin and R2 drivers, a delegation grace period, DNS scan review, host resolver and middleware, a preflight command.
