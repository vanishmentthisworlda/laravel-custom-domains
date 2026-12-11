# Spec: Laravel tenant custom domains on Cloudflare (zone delegation)

Status: ready-for-agent

## Problem Statement

Many Laravel products let each tenant or brand connect its own domain, and each one tends to rebuild the feature from scratch, so the implementations drift apart: one creates zones and requires the apex first, another demands a TXT proof and derives the apex itself, a third never creates zones but attaches R2 custom domains. Bugs fixed in one project stay unfixed in the others. A delegation check gets written but never scheduled. A customer's nameservers get moved without first importing their existing DNS records, which breaks their email. This package does it once and does it correctly.

## Solution

A private Composer package with no screens. A host app installs it, sets a Cloudflare API token and account ID, adds a trait to its tenant model, and gets the whole custom-domain lifecycle:

- A tenant enters a domain. If the apex is new, the package works out the apex using the Public Suffix List and warns that the **apex's** nameservers must move. It refuses to continue until the tenant confirms. It then creates the zone in the operator's account, scans the existing DNS records so the tenant can review them, and returns the nameservers to set at the registrar.
- A subdomain under an apex the tenant has already connected is just one DNS record.
- The operator (decided by a Gate the host app defines) can add a subdomain under **any** active zone in the account as one DNS record, without the apex-first flow.
- Status updates on its own through a check the package schedules itself, and events let the app react.
- The step that connects the domain to the app is pluggable: an origin driver (proxied A/AAAA/CNAME records) is built in, and an R2 custom-domain driver serves CDN-style apps.
- A request lookup maps an incoming host to its owning model, with a cache and optional middleware.

## User Stories

1. As an operator, I want to configure one Cloudflare API token and account ID per app through the environment, so that each deployment manages its own customer zones.
2. As an operator, I want a preflight command that verifies the token, the account access, the zone count and plan breakdown, and which permissions it could check, so that misconfiguration shows up at deploy time and not when the first customer signs up.
3. As an operator, I want the preflight to fail with a non-zero exit code when a required setting is missing, so that deploy pipelines stop.
4. As a developer, I want to add a `HasCustomDomains` trait to any Eloquent model (Brand, Tenant, Workspace), so that the package fits every app's tenancy model.
5. As a tenant, I want to enter a domain and see, before anything is created, exactly which apex's nameservers will have to move, so that I'm not given false hope when my apex hosts important things.
6. As a tenant, I want to confirm that I understand the nameserver change explicitly, so that nothing happens to my DNS by accident.
7. As an operator, I want the server to refuse zone creation without that confirmation, even if a client bypasses the UI, so that the rule can't be skipped.
8. As a tenant, I want to enter `shop.example.com` without adding `example.com` first, and have the package derive and add the apex for me, so that I don't need to understand zones.
9. As a tenant, I want the apex derived correctly for multi-label suffixes like `co.uk` or `com.au`, so that the right zone is created.
10. As a tenant, I want to see the nameservers I need to set at my registrar, so that I can complete delegation.
11. As a tenant, I want the package to scan my existing DNS records when my zone is created and show them to me, so that my email and other sites keep working after I switch nameservers.
12. As a tenant, I want to accept or reject each scanned record, so that only the records I want are kept.
13. As a tenant, I want to see a clear status (pending, awaiting nameservers, active, delegation lost, failed) with a reason, so that I know what to do next.
14. As a tenant, I want a "check now" button that is rate-limited, so that I can confirm quickly after changing nameservers without abusing the API.
15. As an operator, I want the package to schedule its own status checks every five minutes, without overlap and on one server, so that no app forgets to wire a cron.
16. As an operator, I want zones whose nameservers were never changed released after 48 hours (configurable), so that my account doesn't fill with abandoned pending zones.
17. As a tenant, I want my domain kept serving for 72 hours (configurable) if its nameservers disappear, and restored automatically if they come back, so that a registrar glitch doesn't take my site down.
18. As an operator, I want a domain that stays undelegated past the grace period to fail and its zone to be released, so that stale domains don't live forever.
19. As a developer, I want `DomainActivated`, `DomainDelegationLost` and `DomainFailed` events, so that my app can send emails, publish content or clean up.
20. As a tenant, I want a subdomain under an apex I already own and have connected to become active with a single DNS record, so that adding subdomains is instant.
21. As a tenant, I want a subdomain whose apex is still waiting for nameservers to be connected automatically once the apex becomes active, so that I don't have to come back.
22. As an operator, I want to add a subdomain under any active zone in my Cloudflare account with one DNS record and no apex flow, so that I can use my own domains in my apps.
23. As an operator, I want that shortcut refused if a DNS record with that name already exists, so that live records are never overwritten.
24. As a tenant, I must not be able to add a subdomain under another tenant's apex or under the operator's zones, so that nobody can hijack a domain they don't control.
25. As a tenant, I want a refusal message that doesn't reveal who holds a domain, so that tenant data isn't leaked.
26. As a tenant whose domain is already on another Cloudflare account, I want a specific message telling me to remove it there first, so that I can fix it myself.
27. As an operator, I want hostnames unique across all tenants, so that two tenants can never claim the same host.
28. As an operator, I want my app's own hosts reserved, so that no tenant can claim them or anything under them.
29. As a developer, I want the origin driver to create proxied records for the apex (with an optional `www`) and one record per subdomain, targeting either IPs or a CNAME host, so that traffic reaches my app through Cloudflare and the origin IP stays hidden.
30. As a developer, I want the SSL mode of created zones configurable (default `full`), so that it matches my origin's certificate setup.
31. As a tenant, I want an existing same-name record replaced only if I confirmed it in the DNS review, so that nothing I rely on is deleted silently.
32. As a developer of a CDN app, I want an R2 driver that attaches the domain to a bucket my app chooses, and reports active only when ownership and SSL are active, so that a CDN app serving from R2 can use the package.
33. As a developer, I want `CustomDomains::ownerFor($host)` cached and invalidated whenever a domain changes, so that host-to-tenant resolution is fast and correct.
34. As a developer, I want optional middleware that binds the owner to the request and can return 404 for unknown hosts, so that routing is one line.
35. As a tenant, I want to remove a domain. Removing an apex removes its subdomains and releases the zone, and records on operator zones remove only the record, so that cleanup is complete but never touches zones that aren't mine.
36. As an operator, I want removing an apex refused while a subdomain under it belongs to someone else, so that one tenant can't break another's domain.
37. As a tenant, I want to retry a failed domain, so that a temporary Cloudflare error isn't permanent.
38. As an operator, I want a retried zone-creation job to adopt the zone it created itself before crashing, so that retries are idempotent.
39. As a developer migrating an existing app, I want to adopt existing domains and zones into the package's table without calling Cloudflare, so that live customers never re-delegate.
40. As a developer, I want a publishable Vue starter page, so that I have a working UI to copy instead of starting from nothing.
41. As an operator, I want the Public Suffix List bundled and refreshable on a schedule, so that apex detection works offline and stays current.

## Implementation Decisions

**Distribution and support.** Private GitHub repository installed through Composer `vcs`, plus a `path` repository during local development. Supports Laravel 12 and 13 on PHP 8.2+. The test suite runs on PHP 8.3+ because Pest 4 requires it.

**Modules.**
- *Cloudflare client*: a thin wrapper over Laravel's HTTP client using a bearer token, base URL and timeout. It unwraps the Cloudflare envelope and turns errors into a typed exception carrying Cloudflare's error codes. It is the only module that talks HTTP. Endpoints: zones (create, find by name in the account, get, delete, activation check), DNS records (list by name, create, delete, scan trigger, scan review list and apply), zone SSL setting, R2 bucket custom domains (attach, get, delete), token verify, account get.
- *Hostnames*: cleans up input (trim, lowercase, strip the scheme, path, port, trailing dot and leading `*.`; check label syntax; at most 253 characters) and derives the registrable domain from the Public Suffix List. It refuses a bare public suffix.
- *Domain model*: one table, `custom_domains`, with a polymorphic owner.
- *Planner / policy*: given owner, hostname and actor, decides how the domain gets added: refuse, create a **zone** (new apex, needs confirmation), attach a **record** under the tenant's own apex (`tenant_apex`), or attach a **record** under an operator zone (`operator_zone`). It is a pure decision over database state plus one "does an active zone exist for this apex in the account" lookup.
- *Actions*: `preview`, `add`, `checkNow`, `retry`, `remove`, `reviewScannedRecords`, `adopt`. They are exposed through a `CustomDomains` manager/facade.
- *Jobs*: provision a zone, attach records, check status, release. All use 3 tries with backoff [30, 120] and leave the domain Failed with a reason after the last try.
- *Scheduler*: the package registers `custom-domains:check` (default every five minutes, without overlap, on one server) and a weekly Public Suffix List refresh. Both can be switched off in config.
- *Drivers* (connect the domain to the app): `attach(domain)`, `status(domain)` returning live/pending/error, and `detach(domain)`. `origin` and `r2` are built in, and custom drivers can be registered.
- *Resolver*: `ownerFor(host)` with a cache, plus middleware.
- *Console*: `custom-domains:preflight`, `custom-domains:check`, `custom-domains:refresh-psl`.

**Schema (`custom_domains`).** ULID id; owner morphs; `hostname` (unique); `apex`; `kind` (apex | subdomain); `mode` (zone | record); `via_operator` (bool); `parent_id` (nullable self reference to the tenant's apex row); `driver`; `status`; `status_reason`; `cloudflare_zone_id`; `nameservers` (json); `record_ids` (json); `scanned_records` (json); `replace_existing` (bool); `nameservers_acknowledged_at`; `zone_requested_at`; `activated_at`; `last_checked_at`; `delegation_lost_at`; `failed_at`; timestamps. Indexes on (owner_type, owner_id) and on `apex`.

**Status machine.**
```
pending -> awaiting_nameservers -> active <-> delegation_lost
   |              |                                |
   +-----> failed <------ (48h window / grace 72h / errors)
failed -> pending (retry)
```
A subdomain or record waiting for its apex sits in `awaiting_nameservers` with reason `waiting_for_apex`. Hosts resolve only while `active`, or while `delegation_lost` and still inside the grace period.

**Planning rules, in order.**
1. Invalid or reserved hostname, or hostname already taken by anyone: refuse with a neutral message.
2. The apex is held by this owner: record under the tenant's apex. Allowed while the apex is still pending; it waits for it.
3. The apex is held by another owner: refuse neutrally, unless the actor is the operator and the apex is active, in which case it's a record under an operator zone.
4. The actor is the operator and an active zone exists for the apex in the account: record under an operator zone. It's refused if a DNS record with that name already exists.
5. The zone exists in the account but no row manages it, and the actor isn't the operator: refuse neutrally.
6. Otherwise: create a zone, which requires confirmation. If the hostname is a subdomain, the apex row is created as well, and the subdomain becomes a child record of it.

**Zone creation.** Before creating, look the zone up in our account. If our row had already requested it (a retried job), adopt it. If Cloudflare reports the zone exists elsewhere (error 1061), the domain fails with reason `in_another_account`. After creation: set the SSL mode, store the nameservers, trigger the DNS scan, move to `awaiting_nameservers`.

**Activation.** When the zone becomes active: the driver attaches the records. A same-name A/AAAA/CNAME record blocks this with reason `record_conflict`, unless `replace_existing` is set. Then the domain becomes `active`, child subdomains attach, and `DomainActivated` fires.

**Credentials.** A scoped API token with Zone:Edit, DNS:Edit, Zone Settings:Edit, and account-level zone creation. The R2 driver also needs Workers R2 Storage:Edit. Never use a Global API key.

**Operator.** The host app defines a Gate, `custom-domains.operate` by default (the name is configurable). The package never decides who counts as an operator.

## Testing Decisions

- Tests exercise external behaviour at the highest level: the `CustomDomains` actions, the console commands and the resolver, with Cloudflare faked at the HTTP boundary (`Http::fake`). Tests don't call internal classes when a public action covers the behaviour.
- One opt-in live test runs only when `CF_LIVE_TEST_TOKEN`, `CF_LIVE_TEST_ACCOUNT` and `CF_LIVE_TEST_ZONE` are set. It creates and deletes one TXT record in a throwaway zone.
- Coverage: each planning rule (including every hijack attempt as its own test), the confirmation requirement, the apex derivation for multi-label suffixes, the zone lifecycle across every status transition, the 48-hour release, the 72-hour grace and recovery, idempotent retry, error 1061, record conflict, removal rules, the resolver cache and its invalidation, the origin and R2 drivers, and the preflight exit codes.
- Prior art: the custom-domain test suites of earlier in-house implementations. These are references for scenarios, not code to copy.
- Tooling: Pest 4 and Orchestra Testbench, with CI on Laravel 12 and 13.

## Out of Scope

- Cloudflare for SaaS custom hostnames (a CNAME-only mode). A possible later driver if the number of tenants grows to hundreds.
- Several Cloudflare accounts per app.
- Domain registration or purchase.
- Screens beyond the optional Vue starter page.
- Email, notifications and billing. Apps react to events.

## Further Notes

- Rollout: one app first as the pilot, then the others, R2 apps last. Each app writes a small import command using `adopt()` that doesn't call Cloudflare.
- Not guaranteed, but provable by tests: no cross-tenant hijack paths. Not guaranteed at all: Cloudflare's zone quotas on the operator's plan (the preflight reports them), the completeness of the DNS scan, and future changes to Cloudflare's API (the live test catches these when it's run).
