# AGENTS.md: laravel-custom-domains

This Laravel package lets a tenant connect their own domain to an app. Each customer domain gets a **zone in the operator's Cloudflare account**. The customer moves their nameservers to that zone, and the package does everything after that.

## Read in this order, and stop once you have what you need

| You want to | Read |
|---|---|
| Use the package from an app (add, remove, or check domains; resolve hosts) | [`docs/USAGE.md`](docs/USAGE.md) |
| Change, debug or extend the package itself | [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md), then only the files it points to |
| Learn *why* a rule exists (the original requirements and decisions) | [`docs/SPEC.md`](docs/SPEC.md). Historical: where it disagrees with the two docs above, those docs win |

The docs are a **map of the code**. Trust them first, then open only the file the map names. Re-read the whole codebase only when a doc is demonstrably wrong, and fix the doc in the same change.

## Commands

```bash
php vendor/bin/pest                 # full suite, ~10s, no network (Cloudflare is faked)
php vendor/bin/pest --filter=Docs   # docs-coverage guard only
```

## Invariants: a change that breaks one of these is a bug

1. **A zone is never created without the acknowledgement.** `add()` throws `AcknowledgementRequired` unless `acknowledgeNameserverChange: true` was passed for a `zone` plan.
2. **Operator zones are never deleted.** A row with `mode = record` only ever deletes its own records.
3. **Refusals stay neutral.** Taken, reserved and someone-else's-zone all map to `Reason::Unavailable`, so nobody can probe which domains exist.
4. **Existing DNS records are never overwritten silently.** The origin driver throws `RecordConflict` unless `replace_existing` is true.
5. **Every status change goes through `Lifecycle`.** Jobs, commands and the facade call into it and never write `status` themselves. `CustomDomains::retry()` and `adopt()` are the only exceptions: each resets or seeds a row.
6. **Drivers are idempotent.** `attach()` can run again after a retry, and `detach()` tolerates resources that are already gone.
7. **Cloudflare is faked at the HTTP layer** (`tests/Support/FakeCloudflare.php`). Tests assert on the fake's final state, never on which internal classes were called.

## Maintenance protocol: follow it for every change

Keep the docs as the single source of truth so the next agent never has to re-read the codebase.

1. Before editing, read the matching section of `docs/ARCHITECTURE.md`. The *Change recipes* list every file a typical change touches.
2. Make the change test-first. Add new Cloudflare behaviour to `FakeCloudflare`, not to a mock.
3. In the same commit, update the docs:
   - **New, renamed or removed file in `src/`**: update the *Code map* in `ARCHITECTURE.md`.
   - **Public API change** (a facade method, trait, command, middleware, event, config key, publish tag or `Reason` case): update `USAGE.md`.
   - **Flow or status change**: update the *State machine* and *Flows* in `ARCHITECTURE.md`.
   - **New rule or invariant**: add it here or to the planning rules, not to both.
   - **Behaviour that differs from `SPEC.md`**: write the current behaviour in USAGE or ARCHITECTURE. Leave SPEC as history.
4. `php vendor/bin/pest` must pass. `DocsTest` fails when a `src/` file, facade method, config key or `Reason` case is missing from the docs.
5. Bump the version tag following semver (breaking API change = major) and add a line to [`CHANGELOG.md`](CHANGELOG.md).
