# Changelog

## v0.1.2
- Fix: `adopt()` gave every apex `mode=zone`, so removing an adopted apex that sits on the operator's own zone deleted that zone (invariant 2). An apex is now `zone` only when adopted with `nameservers` or `zone_requested_at`; otherwise `record`. USAGE lists every `adopt()` attribute, including `mode`, `via_operator` and the operator-zone recipe.

## v0.1.1
- Docs for agents: `AGENTS.md`, `docs/USAGE.md`, `docs/ARCHITECTURE.md`, a Boost skill, and a docs-coverage test.

## v0.1.0
- Initial release: zone delegation, operator zones, origin and R2 drivers, a delegation grace period, DNS scan review, host resolver and middleware, a preflight command.
