# Usage: laravel-custom-domains

This guide is for a Laravel 12 or 13 app (PHP 8.2+) that lets tenants connect their own domains through Cloudflare. It covers the whole public API, so you shouldn't need to open `src/`.

**Contents:** [Mental model](#mental-model) · [Install](#install) · [Configuration](#configuration) · [Owners & operator](#owners-and-the-operator) · [Adding a domain](#adding-a-domain) · [Statuses](#statuses) · [Managing domains](#managing-domains) · [Serving requests](#serving-requests) · [Events](#events) · [Drivers](#drivers) · [Commands](#commands) · [Migrating an existing app](#migrating-an-existing-app) · [Reasons](#reasons) · [Point your app's agent here](#point-your-apps-agent-here)

## Mental model

- A customer enters a hostname. The package works out its **apex**, the registrable domain (`shop.example.co.uk` gives `example.co.uk`), using the Public Suffix List.
- **New apex:** the package creates a Cloudflare zone for the apex and returns 2 nameservers. The customer sets them at their registrar. That nameserver change *is* the ownership proof, so there is no TXT step.
  - Because the change moves **all** DNS for the apex, the user must acknowledge it first.
  - Cloudflare's DNS scan imports the customer's existing records so they can review them before switching.
- **Apex already connected by the same owner:** a subdomain is just one DNS record. No acknowledgement is needed.
- **Operator** (the app owner, via a Gate): may add a subdomain under **any active zone** in the Cloudflare account as one record, with no apex flow.
- Once the zone is active, a **driver** connects the hostname to the app: proxied A/AAAA/CNAME records (`origin`) or an R2 bucket custom domain (`r2`).
- A scheduled check moves domains through their [statuses](#statuses) and fires [events](#events).

## Install

```jsonc
// app composer.json
"repositories": [
  { "type": "vcs", "url": "https://github.com/vanishmentthisworlda/laravel-custom-domains.git" }
  // local dev instead: { "type": "path", "url": "../../packages/cloudflare-custom-domains" }
]
```

```bash
composer require vanishmentthisworlda/laravel-custom-domains
php artisan migrate                                        # creates the custom_domains table
php artisan custom-domains:preflight                       # run on every deploy
```

Optional publishing:

| Tag | Publishes |
|---|---|
| `custom-domains-config` | `config/custom-domains.php` |
| `custom-domains-migrations` | the migration (only if you need to edit it) |
| `custom-domains-vue` | `resources/js/components/CustomDomains.vue`, an Inertia + Vue 3 starter page |

**Required runtime:** a queue worker, and the scheduler (`schedule:run` every minute). The package registers its own schedule, so you don't add anything to `routes/console.php`.

## Configuration

`config/custom-domains.php`. The env variables are in brackets.

| Key | Default | Meaning |
|---|---|---|
| `cloudflare.token` | [`CUSTOM_DOMAINS_CLOUDFLARE_TOKEN`, falls back to `CLOUDFLARE_API_TOKEN`] | **Scoped** API token: Zone:Edit, DNS:Edit, Zone Settings:Edit and account-level zone create. The `r2` driver also needs Workers R2 Storage:Edit. Never use the Global API key. |
| `cloudflare.account_id` | [`CUSTOM_DOMAINS_CLOUDFLARE_ACCOUNT_ID`, falls back to `CLOUDFLARE_ACCOUNT_ID`] | Account the zones are created in |
| `cloudflare.base_url`, `cloudflare.timeout` | API v4, 20 seconds | Rarely changed |
| `driver` | `origin` [`CUSTOM_DOMAINS_DRIVER`] | Default driver for new domains |
| `drivers.origin.ipv4` / `ipv6` / `cname` | [`CUSTOM_DOMAINS_ORIGIN_IPV4`, `..._IPV6`, `..._CNAME`] | Origin target. When `cname` is set it wins over the IPs |
| `drivers.origin.www` | `true` | Also point `www.<apex>` at the origin when an apex connects |
| `drivers.r2.bucket_resolver` | `null` | Class implementing `Drivers\R2BucketResolver` (or use a closure, see [Drivers](#drivers)) |
| `ssl_mode` | `full` | Set on every zone the package creates: `off`, `flexible`, `full` or `strict` |
| `operator_gate` | `custom-domains.operate` | Name of the Gate the app defines |
| `reserved_hosts` | [`CUSTOM_DOMAINS_RESERVED_HOSTS`, comma-separated] | The app's own hosts. Nothing equal to, under, or above them can be claimed. Include your app's apex. |
| `delegation_window_hours` | `48` | A pending zone whose nameservers never moved is released after this many hours |
| `delegation_grace_hours` | `72` | A connected domain that loses its nameservers keeps serving this long, then fails |
| `schedule.enabled` | `true` | Set to `false` to schedule `custom-domains:check` yourself |
| `schedule.check_cron` | `*/5 * * * *` | How often the check runs |
| `schedule.active_check_minutes` | `60` | Active domains are re-verified at most this often |
| `schedule.refresh_public_suffix_list` | `true` | Runs `custom-domains:refresh-psl` weekly |
| `check_now.max_attempts`, `check_now.decay_seconds` | 3 per 60 seconds | Rate limit on `checkNow()`, per domain |
| `resolver.cache_store`, `resolver.cache_ttl` | default store, 300 seconds | Host-lookup cache |
| `queue.connection`, `queue.queue` | `null` (app default) | Where the package's jobs run |
| `table` | `custom_domains` | Table name |

## Owners and the operator

Any Eloquent model can own domains. Add the trait:

```php
use Vanishment\CustomDomains\Concerns\HasCustomDomains;

class Brand extends Model { use HasCustomDomains; }

$brand->customDomains;                                              // MorphMany<CustomDomain>
$brand->addCustomDomain('shop.example.com', $user, acknowledgeNameserverChange: true);  // = CustomDomains::add($brand, ...)
```

The app decides who counts as the **operator** by defining the Gate. Without it, nobody is the operator.

```php
Gate::define('custom-domains.operate', fn (User $user) => $user->is_platform_admin);
```

The `$actor` argument is checked against that Gate. If you pass `null`, the actor is never treated as the operator.

To check it yourself, for example to show operator-only UI, call `CustomDomains::isOperator($user)`.

## Adding a domain

Adding is a two-step flow:

1. **`preview()`** shows the user what will happen. It creates nothing, but it can throw `DomainRefused`.
2. **`add()`** runs only after the user has acknowledged the warning, when the plan requires one.

```php
use Vanishment\CustomDomains\Facades\CustomDomains;
use Vanishment\CustomDomains\Exceptions\{DomainRefused, AcknowledgementRequired};

try {
    $plan = CustomDomains::preview($brand, $request->input('hostname'), $request->user());
    // $plan->action               'zone' | 'tenant_apex' | 'operator_zone'
    // $plan->hostname, $plan->apex (normalised; input may include scheme, port, path, "*.", IDN)
    // $plan->needsAcknowledgement() true only for 'zone'
    // $plan->warning()            user-facing text naming the apex whose nameservers must move
    // $plan->toArray()            for Inertia/JSON

    $domain = CustomDomains::add(
        $brand,
        $request->input('hostname'),
        $request->user(),
        acknowledgeNameserverChange: $request->boolean('acknowledge'),
        driver: null,               // null = config('custom-domains.driver')
    );
} catch (AcknowledgementRequired $e) {   // a zone plan without the acknowledgement; $e->apex
    // show $plan->warning() with a checkbox, then resubmit
} catch (DomainRefused $e) {             // $e->reason is a Reason enum
    return back()->withErrors(['hostname' => $e->reason->message()]);
}
```

**Planning rules**, applied in order:

| Situation | Plan / result |
|---|---|
| Invalid hostname / bare public suffix | `DomainRefused(InvalidHostname / NotRegistrable)` |
| Hostname equal to, under, or above a `reserved_hosts` entry | `DomainRefused(Unavailable)` |
| Hostname already exists: same owner / other owner | `AlreadyAdded` / `Unavailable` |
| The owner's own apex row exists | `tenant_apex`: one record under it. Refused with `ApexFailed` if that apex failed and has no zone |
| Another owner's apex row exists | Operator, apex active: `operator_zone` (refused with `RecordExists` if a record with that name exists). Anyone else: `Unavailable` |
| A zone exists in the account that the package doesn't manage | Operator: `operator_zone` if the zone is active (otherwise `ZoneNotActive`; `RecordExists` applies too). Anyone else: `Unavailable` |
| Otherwise | `zone`: a new zone for the apex. **Requires the acknowledgement.** A subdomain input also creates the apex row; the subdomain connects once the apex is active |

`add()` returns the row immediately. Cloudflare work runs in queued jobs: `ProvisionZone` for zones, `CheckDomain` for records. With a `sync` queue that work happens inline, and a Cloudflare exception can propagate out of `add()`.

## Statuses

Each `CustomDomain` has `status` (`Enums\DomainStatus`) and, when there's something to explain, `status_reason` (`Enums\Reason`).

| Status | Meaning | Serving? |
|---|---|---|
| `pending` | Row created; the zone is being provisioned | no |
| `awaiting_nameservers` | Waiting for the registrar change. Reason is `waiting_for_apex` (a subdomain waiting for its apex) or `attaching` (zone active, driver still connecting, e.g. R2 SSL) | no |
| `active` | Connected | yes |
| `delegation_lost` | Nameservers moved away; recovers automatically if they come back | yes, for `delegation_grace_hours` |
| `failed` | See `status_reason` and [Reasons](#reasons) | no |

For the UI, `$domain->present()` returns a JSON-ready array: `id`, `hostname`, `apex`, `kind`, `mode`, `status`, `status_label`, `reason`, `message` (user-safe), `nameservers` (only for zone rows), `serving`, `parent_id`, `activated_at` and `last_checked_at`.

Other model API:
- `isServing()`, `ownsZone()` (the row has its own zone)
- `isOwnedBy($model)`
- `owner`, `parent` and `children` relations
- the `ownedBy($model)` scope

`record_ids` and `meta` are hidden from serialisation.

## Managing domains

```php
CustomDomains::checkNow($domain);                    // bool; false when rate-limited. Requests a Cloudflare activation check, then checks
CustomDomains::retry($domain);                       // only for failed domains; keeps an existing zone
CustomDomains::remove($domain);                      // see below
CustomDomains::scannedRecords($apex);                // array of records from Cloudflare's DNS scan (zone rows only); cached on the row
CustomDomains::reviewScannedRecords($apex, $acceptIds, $rejectIds);   // import or discard scanned records
CustomDomains::replaceConflictingRecords($domain);   // tenant confirmed: replace existing A/AAAA/CNAME records with that name, then retry
```

**`remove()`:**
- **Apex:** deletes its subdomains and releases the zone. It throws `DomainRefused(HasForeignSubdomains)` if any subdomain belongs to another owner, for example an operator record under a tenant's apex.
- **Subdomain or operator record:** deletes only its own records. An operator zone is never deleted.
- The rows are deleted immediately. The Cloudflare clean-up runs in a queued job with retries.

**Record conflicts:** if an imported record already uses the hostname, activation stops with `failed` / `record_conflict`. Show `message` and offer `replaceConflictingRecords()`. Subdomains under that apex still connect.

## Serving requests

```php
CustomDomains::ownerFor($request->getHost());    // ?Model; only serving domains; cached; accepts host:port and mixed case
CustomDomains::domainFor($host);                  // ?CustomDomain
```

The `custom-domains` middleware is registered as an alias:

```php
Route::middleware('custom-domains')->group(...);          // binds the owner if the host is a custom domain
Route::middleware('custom-domains:required')->group(...); // 404 for any host that isn't a serving custom domain

$request->attributes->get('custom_domain');         // CustomDomain
$request->attributes->get('custom_domain_owner');   // owner model
app('custom-domains.owner');                         // same, from the container
```

The cache entry for a host is cleared automatically whenever its row is saved or deleted.

## Events

All events are in `Vanishment\CustomDomains\Events`:

| Event | Properties | When |
|---|---|---|
| `DomainActivated` | `$domain` | Becomes active, including on recovery from `delegation_lost` |
| `DomainDelegationLost` | `$domain` | Nameservers moved away (the grace period starts) |
| `DomainFailed` | `$domain`, `$reason` | Any transition to `failed` |

## Drivers

| Driver | What it does on connect | Active when |
|---|---|---|
| `origin` | Proxied A/AAAA records, or a CNAME, for the hostname. Apexes also get `www.` | Records created |
| `r2` | Attaches an R2 custom domain to a bucket | Cloudflare reports ownership **and** SSL `active` |

```php
// r2: say which bucket serves a domain (in a service provider's boot)
CustomDomains::resolveR2BucketUsing(fn (CustomDomain $domain) => $domain->owner->r2_bucket);

// custom driver: implements Vanishment\CustomDomains\Drivers\Driver
CustomDomains::extend('vercel', fn () => new VercelDriver(...));
CustomDomains::add($owner, 'shop.example.com', $user, true, driver: 'vercel');
```

**R2 and subdomains in a new zone:** when a tenant adds `cdn.example.com` and the package creates the `example.com` zone for it, the apex row only carries the zone. It is never attached to the bucket, so the tenant's own site on `example.com` is untouched. To serve the apex from the bucket as well, add `example.com` itself (before the subdomain). A custom driver gets the same behaviour by implementing the marker interface `Drivers\ServesRequestedHostsOnly`; without it (like `origin`) the apex is attached too.

The `Driver` contract has four methods:
- `attach($domain, $zoneId)`: must be idempotent, and may set `record_ids` / `meta`.
- `status($domain)`: returns a `DriverStatus` of `Live`, `Pending` or `Error`.
- `detach($domain)`: must tolerate resources that are already gone.
- `diesWithZone()`: return true if deleting the zone removes what `attach` created.

## Commands

| Command | Purpose |
|---|---|
| `custom-domains:check [--all]` | Queues status checks for root domains, and for subdomains whose driver is still connecting (e.g. R2 SSL). Scheduled every 5 minutes. `--all` includes active domains checked recently |
| `custom-domains:preflight [--write-test=<zone>]` | Checks the config, token, account access and zone count. `--write-test` proves DNS:Edit by creating and deleting a TXT record in a zone you own. Exits non-zero on failure, so use it in deploys |
| `custom-domains:refresh-psl` | Downloads the latest Public Suffix List into `storage/framework/cache`. Scheduled weekly. A bundled copy is the fallback |

## Migrating an existing app

Use `CustomDomains::adopt($owner, $attributes)` once per existing domain. It makes no Cloudflare calls, so live customers never change nameservers again.

- **Required:** `hostname`.
- **Optional:** `cloudflare_zone_id`, `nameservers`, `record_ids` (so `remove()` can clean up), `parent_id`, `status`, `status_reason`, `driver`, `meta`, `mode`, `via_operator`. Any other column is accepted as well.
- **Defaults:** `status` = `active`; `apex` and `kind` are derived from the hostname.
- **`mode`:** `zone` (removing the row deletes the Cloudflare zone) only for an apex adopted **with `nameservers` or `zone_requested_at`**, because either proves the package's flow created the zone. Everything else is `record`, so adopting a domain that sits on the operator's own zone can never lead to that zone being deleted. Pass `mode` to override.
- **Operator-zone domains** (a record on a zone the app's operator owns, with no package-managed apex): pass `cloudflare_zone_id` and `via_operator: true` and leave `parent_id` empty. The row then polls that zone itself. For the `r2` driver, also pass `meta: ['bucket' => ..., 'zone_id' => ...]` so the attach step is skipped.

Adopt apex rows before their subdomains so you can pass `parent_id`. Keep the app's old domain table until the package is proven in production.

## Reasons

`Enums\Reason`. Use `->message()` for user-facing text.

| Value | Kind | Meaning / what to do |
|---|---|---|
| `invalid_hostname` | refusal | Not a valid domain |
| `not_registrable` | refusal | A bare public suffix such as `co.uk` |
| `unavailable` | refusal | Neutral on purpose: taken, reserved, or someone else's zone |
| `already_added` | refusal | Same owner, same hostname |
| `record_exists` | refusal | Operator path: a record with that name already exists |
| `zone_not_active` | refusal | Operator path: the zone exists but isn't active |
| `apex_failed` | refusal | The owner's apex failed without a zone: retry or remove it first |
| `has_foreign_subdomains` | refusal | `remove()` on an apex with another owner's subdomains |
| `waiting_for_apex` | status | Subdomain waiting for its apex |
| `attaching` | status | Zone active, driver still connecting |
| `in_another_account` | failed | Cloudflare error 1061: the user must remove the domain from the other Cloudflare account, then `retry()` |
| `delegation_window_expired` | failed | Nameservers not changed within 48 hours. The zone was released, so add the domain again |
| `delegation_lost` | status / failed | Nameservers moved away. Failed once the grace period ends; the zone is released if the package owned it |
| `zone_deleted` | failed | The zone was removed outside the package |
| `record_conflict` | failed | Existing record with that name: `replaceConflictingRecords()` |
| `parent_failed` | failed | The subdomain's apex failed |
| `driver_error` | failed | Driver could not connect (e.g. R2 ownership `blocked`): `retry()` |
| `cloudflare_error` | failed | Provisioning failed after retries, or the zone already exists in the account but isn't managed here |

## Point your app's agent here

Add this line to the consuming app's `AGENTS.md` or `CLAUDE.md`:

```md
- Tenant custom domains use vanishmentthisworlda/laravel-custom-domains: read vendor/vanishmentthisworlda/laravel-custom-domains/docs/USAGE.md before touching domain code.
```

Apps that use Laravel Boost also pick up the package skill (`resources/boost/skills/custom-domains`) when they run `php artisan boost:install`.
