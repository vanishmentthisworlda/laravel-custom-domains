# Architecture: laravel-custom-domains

This is the map of the package internals. Read the section you need, then open only the files it names. For the public API see [`USAGE.md`](USAGE.md). The invariants and the maintenance protocol are in [`../AGENTS.md`](../AGENTS.md).

**Contents:** [Layers](#layers) · [Code map](#code-map) · [Data model](#data-model) · [State machine](#state-machine) · [Flows](#flows) · [Cloudflare client](#cloudflare-client) · [Testing](#testing) · [Change recipes](#change-recipes) · [Known limits](#known-limits)

## Layers

```
App ──► Facades\CustomDomains ──► CustomDomains (public API)
                                     │
            ┌────────────────────────┼────────────────────────────┐
            ▼                        ▼                            ▼
  Planning\Planner           Jobs (queued)                  Resolver (host → owner, cached)
  decides & refuses          ProvisionZone / CheckDomain          ▲
            │                ReleaseRemote                       │
            │                        │                     Http\Middleware
            │                        ▼
            │                    Lifecycle  ◄── Console\CheckCommand (scheduled)
            │                 (ALL status transitions)
            │                    │         │
            ▼                    ▼         ▼
       Cloudflare\Client ◄── DriverManager → Drivers\{Origin,R2,custom}
       (thin wrapper on Laravel Http; the only class that talks to Cloudflare)
```

- **Planner** decides *what* is allowed.
- **Lifecycle** decides *what happens next*.
- **Drivers** decide *how a hostname reaches the app*.
- **Client** is plain I/O.
- **CustomDomains** coordinates the others. It writes rows, dispatches jobs, and holds no rules of its own beyond `remove()`'s foreign-subdomain check.

## Code map

Every file under `src/`. `DocsTest` fails if one is missing from this table.

| File | Responsibility |
|---|---|
| `src/CustomDomains.php` | Public API: `preview`, `add` (rows plus jobs in a transaction), `checkNow`, `retry`, `replaceConflictingRecords`, `remove` (snapshots plus `ReleaseRemote`), `scannedRecords`, `reviewScannedRecords`, `adopt`, `ownerFor`, `domainFor`, `isOperator`, `extend`, `resolveR2BucketUsing` |
| `src/CustomDomainsServiceProvider.php` | Binds the singletons, merges config, loads migrations, registers the middleware alias, publish tags, commands and schedule |
| `src/Facades/CustomDomains.php` | Facade over `CustomDomains`. Keep the `@method` docblock in sync |
| `src/Planning/Planner.php` | The planning rules (USAGE → *Planning rules*): normalise, reserved hosts, duplicates, own apex, foreign apex, unmanaged zone, new zone. `isOperator()` checks the Gate |
| `src/Planning/Plan.php` | Value object: `action` (`ZONE` / `TENANT_APEX` / `OPERATOR_ZONE`), `hostname`, `apex`, `parent`, `zoneId`, plus `kind()`, `needsAcknowledgement()`, `warning()` and `toArray()` |
| `src/Lifecycle.php` | Every status transition: `provision`, `check`, `checkChild`, `activate`, `loseDelegation`, `fail`, `cascadeToChildren`, `detachNonZoneResources`. The only writer of `status`, apart from `retry` and `adopt` |
| `src/Resolver.php` | Host → domain/owner. Caches the host → id result, including misses (as `false`), and re-checks `isServing()` on every hit |
| `src/DriverManager.php` | Builds drivers by name (`origin`, `r2`, `extend()`ed). Holds the R2 bucket resolver |
| `src/Drivers/Driver.php` | Driver contract: `attach`, `status`, `detach`, `diesWithZone` |
| `src/Drivers/DriverStatus.php` | `Live`, `Pending`, `Error` |
| `src/Drivers/OriginDriver.php` | Proxied A/AAAA or CNAME, plus `www.` for an apex. Detects conflicts on every name before writing anything, and throws `RecordConflict` unless `replace_existing`. Stores `record_ids` and `meta.zone_id` |
| `src/Drivers/R2Driver.php` | R2 custom domain. Stores `meta.bucket` and `meta.zone_id`; attach is skipped once `meta.bucket` is set. Treats HTTP 409 as already attached. Status comes from ownership plus SSL. `diesWithZone()` is false |
| `src/Drivers/R2BucketResolver.php` | Interface for a class-based bucket resolver |
| `src/Drivers/ServesRequestedHostsOnly.php` | Marker interface (R2Driver has it): an apex row created only for a requested subdomain gets `meta.zone_only` and is never attached |
| `src/Drivers/ZoneOnlyDriver.php` | No-op driver `Lifecycle::activate` uses for `meta.zone_only` rows: live as soon as the zone is |
| `src/Cloudflare/Client.php` | API v4 calls for zones, DNS records, the DNS scan, SSL settings, R2 custom domains, token verify and the account. `CODE_ZONE_ALREADY_EXISTS = 1061` |
| `src/Cloudflare/CloudflareException.php` | `status`, `errors`, `hasCode(...)`, `isNotFound()` |
| `src/Models/CustomDomain.php` | Eloquent model (ULID): casts, `owner`/`parent`/`children` relations, `ownedBy` scope, `isOwnedBy`, `sameOwnerAs`, `ownsZone`, `isServing`, `present()`. Saving or deleting it clears the Resolver cache |
| `src/Concerns/HasCustomDomains.php` | Owner trait: `customDomains()` and `addCustomDomain()` |
| `src/Enums/DomainStatus.php` | Statuses. `watched()` lists those the check command polls; `label()` gives the UI text |
| `src/Enums/Reason.php` | Refusal and lifecycle reasons, with user-safe `message()` |
| `src/Enums/DomainKind.php` | `apex` / `subdomain` |
| `src/Enums/DomainMode.php` | `zone` (the row owns a Cloudflare zone) / `record` (the row owns only records) |
| `src/Events/DomainActivated.php` | Event (`$domain`) |
| `src/Events/DomainDelegationLost.php` | Event (`$domain`) |
| `src/Events/DomainFailed.php` | Event (`$domain`, `$reason`) |
| `src/Exceptions/DomainRefused.php` | Thrown by Planner and `remove()`. Carries `$reason` |
| `src/Exceptions/AcknowledgementRequired.php` | Thrown by `add()` for an unacknowledged zone plan. Carries `$apex` |
| `src/Exceptions/RecordConflict.php` | Internal: thrown by a driver, caught by `Lifecycle::activate()` |
| `src/Jobs/ProvisionZone.php` | Calls `Lifecycle::provision`. 3 tries, backoff [30, 120]. `failed()` → `fail(CloudflareError)` without releasing the zone |
| `src/Jobs/CheckDomain.php` | Calls `Lifecycle::check`. `ShouldBeUnique` per domain, `uniqueFor` 240s. 3 tries |
| `src/Jobs/ReleaseRemote.php` | Cleans up Cloudflare after rows are deleted, working from attribute snapshots. 5 tries, backoff [30, 120, 600, 1800] |
| `src/Console/CheckCommand.php` | `custom-domains:check`: queues `CheckDomain` for **root** rows (`parent_id` null) that are zone rows or have a `cloudflare_zone_id`. Active rows are skipped until `active_check_minutes` has passed, unless `--all` |
| `src/Console/PreflightCommand.php` | `custom-domains:preflight`: config, token, account, zone summary, optional `--write-test` |
| `src/Console/RefreshPublicSuffixListCommand.php` | `custom-domains:refresh-psl`: downloads and sanity-checks the PSL, writes it to `storage/framework/cache`, flushes the rules |
| `src/Http/Middleware/ResolveCustomDomainOwner.php` | Alias `custom-domains[:required]`: binds `custom_domain` and `custom_domain_owner` on the request, and `custom-domains.owner` in the container |
| `src/Support/Hostname.php` | `normalize()` (scheme, path, port, `*.`, IDN → ASCII; label validation), `apex()` (PSL ICANN section only, so private suffixes like `github.io` are ignored), `isUnder()`. The PSL comes from the refreshed copy, else the bundled `resources/psl/public_suffix_list.dat` |

Outside `src/`:
- `config/custom-domains.php`
- `database/migrations/*_create_custom_domains_table.php`
- `resources/stubs/CustomDomains.vue` (the publishable UI)
- `resources/boost/skills/custom-domains/SKILL.md` (Boost skill for consuming apps)
- `resources/psl/` (the bundled PSL)

## Data model

There is one table, `custom_domains` (configurable). Every row is one hostname.

| Column | Notes |
|---|---|
| `id` | ULID |
| `owner_type`, `owner_id` | Polymorphic owner (`morphs`) |
| `hostname` | **Unique**, normalised. This is the main guard against races |
| `apex` | Registrable domain (indexed) |
| `kind` | `apex` / `subdomain` |
| `mode` | `zone` means the row created and owns the Cloudflare zone, so only `kind=apex` rows created by a `zone` plan (or adopted with `nameservers` / `zone_requested_at`) have it. `record` means the row owns only DNS records or a driver resource |
| `via_operator` | Created through the operator path |
| `parent_id` | The apex row this record lives under. For a record in an unmanaged operator zone it is null, and `cloudflare_zone_id` is set on the record row itself |
| `driver` | Driver name, fixed at creation |
| `status`, `status_reason` | `DomainStatus`, `Reason` |
| `cloudflare_zone_id`, `nameservers` | Set on zone rows after provisioning. Set on root operator-record rows (the zone id only) |
| `record_ids`, `meta` | Driver bookkeeping, e.g. `meta.zone_id` and `meta.bucket`. Hidden from serialisation |
| `scanned_records` | Cached DNS scan results (zone rows) |
| `replace_existing` | Tenant allowed the driver to replace conflicting records |
| `nameservers_acknowledged_at` | Audit trail of the acknowledgement (zone rows) |
| `zone_requested_at` | Starts the delegation window. Also used to adopt our own zone on a retry |
| `activated_at`, `last_checked_at`, `delegation_lost_at`, `failed_at` | Timestamps the lifecycle relies on |

**Root vs child.** A child has a `parent_id` and never polls Cloudflare itself. `Lifecycle::checkChild()` derives its state from the parent, and parents push changes down through `cascadeToChildren()`.

## State machine

```
           ProvisionZone                 zone active + driver Live
 pending ───────────────► awaiting_nameservers ─────────────────────► active
   │ (1061 / unmanaged       │  ▲ reason: waiting_for_apex | attaching   │  ▲
   │  zone / job failed)     │  └─ driver Pending                        │  │ zone active again
   ▼                         │ > delegation_window_hours (zone released) │  │ (DomainActivated)
 failed ◄────────────────────┘                                           ▼  │
   ▲                                                               delegation_lost
   └──────────── > delegation_grace_hours (zone released if mode=zone) ──┘
 Also → failed: zone_deleted, record_conflict / driver_error (zone kept), parent_failed
 failed ──retry()──► pending (zone rows → ProvisionZone; others → CheckDomain)
```

What happens to the subdomains when the parent changes, inside `Lifecycle::fail()` and `checkChild()`:

| Parent event | Children |
|---|---|
| Becomes active | Re-checked, then activate |
| `delegation_lost` | Become `delegation_lost` with the parent's `delegation_lost_at`, so they share one grace period |
| Fails with `record_conflict` / `driver_error` while its zone exists | Children **still activate**, because the zone works (`zoneStillLive()`) |
| Any other failure | Children fail with `parent_failed`. If the zone was released, their non-zone resources (R2) are detached first |

## Flows

**Adding a new apex** (`zone` plan):
1. `add()` creates the apex row: `mode=zone`, `pending`, `nameservers_acknowledged_at` set. For a subdomain input it also creates the child (`record`, `awaiting_nameservers`/`waiting_for_apex`). If that driver implements `ServesRequestedHostsOnly` (R2), the apex row gets `meta.zone_only`: it only carries the zone, and `activate()` uses `ZoneOnlyDriver` for it instead of attaching the apex.
2. It dispatches `ProvisionZone`, which runs `Lifecycle::provision`:
   - `findZone(apex)`. If the zone exists, it is adopted only when `created_on` ≥ `zone_requested_at` − 5 minutes, which is our own crash-retry. Otherwise the row fails with `cloudflare_error`.
   - Otherwise it sets `zone_requested_at` and calls `createZone`. Error 1061 → `in_another_account`.
   - It saves the zone id and nameservers. Setting the SSL mode and triggering the DNS scan are soft calls: their failures are logged, not fatal.
   - Status moves to `awaiting_nameservers`, then `check()` runs.
3. Every 5 minutes `CheckCommand` dispatches `CheckDomain` for root rows, plus for children in `awaiting_nameservers`/`attaching` (their driver is still connecting and an already-active parent never cascades again). `CheckDomain` runs `Lifecycle::check`, which calls `getZone` (children go through `checkChild`):
   - `active` → `activate()`: `driver->attach` (only if not already active), `driver->status`, then `active`, `DomainActivated`, cascade to the children.
   - Not active and still awaiting → fail when the window expires (releasing the zone).
   - Not active while active or `delegation_lost` → `loseDelegation()`.

**Adding a record** (`tenant_apex` / `operator_zone`): `add()` creates a `record` row and dispatches `CheckDomain`.
- With a parent, `checkChild()` activates it if the parent's zone is live.
- Without a parent (an unmanaged operator zone), `check()` polls that zone like a root row. Because `ownsZone()` is false, the zone is never released, only failed.

**Removal:** `CustomDomains::remove()`:
1. Refuses if any child has a different owner.
2. Builds snapshots. Children whose driver `diesWithZone()` are skipped when the zone is being deleted.
3. Deletes the rows in a transaction.
4. Dispatches `ReleaseRemote`, which detaches drivers, then deletes the zone (zone rows only).

**Host resolution:** `Resolver::domainFor` normalises the host, looks up the cached id (falls back to a DB query), loads the row, and returns it only if `isServing()`. Model `saved`/`deleted` hooks clear the cache key.

## Cloudflare client

- Base: Laravel `Http` with a bearer token and the configured timeout.
- `send()` throws `CloudflareException` when `success` is false or the HTTP status is not 2xx. The exception carries the HTTP status and Cloudflare's `errors[]`.
- Endpoints used:
  - zones: list by name, create (`type: full`, account id), get, delete, `activation_check`, and `settings/ssl` (PATCH)
  - `dns_records`: list by name, create, delete, plus `scan/trigger` and `scan/review` (GET, and POST with `accepts`/`rejects`)
  - `accounts/{id}/r2/buckets/{bucket}/domains/custom[/{domain}]`
  - `user/tokens/verify`
  - `accounts/{id}`
- To add an endpoint: add a method on `Client`, add the matching route to `FakeCloudflare::handle()`, and test through the public API.

## Testing

- **Stack:** Pest 4 + Orchestra Testbench, SQLite in memory, `sync` queue, `array` cache.
- `tests/TestCase.php` defines the `Tenant` (with `HasCustomDomains`) and `User` test models, the operator Gate (`is_operator`), an origin IP, and `reserved_hosts = [panel.myapp.com]`.
- `tests/Pest.php` has the helpers: `cf()` (the shared `FakeCloudflare`), `tenant()`, `operator()` and `member()`.
- `tests/Support/FakeCloudflare.php` is a stateful in-memory API. It holds `zones`, `records`, `scan`, `r2` and `calls`, with the switches `foreignZones` (returns 1061) and `down` (returns 500). The helpers are `addZone`, `setZoneStatus` (simulates the registrar change), `addRecord`, `recordsIn`, `called` and `r2Status`.
- `tests/Feature/*Test.php` are grouped by behaviour:
  - `ZoneLifecycle`
  - `PlanningSecurity`
  - `DelegationAndConflict`
  - `RemovalAndResolution`
  - `R2Driver`
  - `HostnameScanPreflight`
  - `Live` (opt-in through the `CF_LIVE_TEST_*` env variables)
  - `Docs` (doc coverage)
- **Time:** use `$this->travel(...)` to test windows and grace periods.
- **Pitfalls:**
  - With a `sync` queue, job exceptions propagate to the caller of `add()`.
  - Zones are apex-level, so a test must `addZone('example.com')`, never `addZone('cdn.example.com')`.
  - Use `array_merge`, not `+`, when overriding row attributes: `+` keeps the left-hand keys.
- CI runs `.github/workflows/tests.yml` on Laravel 12 and 13 with PHP 8.3 and 8.4.

## Change recipes

| Change | Touch |
|---|---|
| New planning rule | `Planner::plan()` (order matters), a new `Reason` case with its `message()` if the user must see it, a `PlanningSecurityTest` case, USAGE *Planning rules* and *Reasons* |
| New status or transition | `DomainStatus` (plus `watched()` and `label()`), `Lifecycle`, the *State machine* above, USAGE *Statuses* |
| New driver shipped by the package | `src/Drivers/<Name>Driver.php`, register it in `DriverManager::driver()`, config `drivers.<name>`, client methods plus `FakeCloudflare` routes, a test file, USAGE *Drivers*, the Code map |
| New facade action | A method on `CustomDomains`, a `@method` line on the Facade, USAGE *Managing domains* (`DocsTest` checks this) |
| New config key | `config/custom-domains.php`, USAGE *Configuration* (`DocsTest` checks the top-level keys) |
| New event | `src/Events/<Name>.php`, dispatched from `Lifecycle`, USAGE *Events*, the Code map |
| Schema change | A **new** migration file. Never edit a released one, because apps have already run it. Update *Data model* |
| Release | All tests green, a `CHANGELOG.md` line, then `git tag vX.Y.Z && git push origin vX.Y.Z` |

## Known limits

- `Resolver` caches host → id, but still loads the row by primary key on every hit (one indexed query). To remove that query, cache the serialised row and the owner, and invalidate on `saved`/`deleted`.
- The request body for accepting scanned records (`accepts`/`rejects`) follows Cloudflare's docs but has only been tested against the fake. Verify it with the live test.
- There's no zone quota check. `preflight` reports the count only.
- The composer constraint allows PHP 8.2, but the suite runs on 8.3 and later because Pest 4 requires it.
- `remove()` deletes rows before the remote clean-up. If `ReleaseRemote` runs out of retries, leftover zones or records need manual clean-up; search the logs for `custom-domains:`.
