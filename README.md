# laravel-custom-domains

Tenant custom domains on Cloudflare for Laravel 12 and 13. Each tenant gets a **zone in your Cloudflare account**: they point their nameservers at it, and the package handles everything after that. Before the zone is created, the package warns that the nameservers must move and requires the user to confirm. It imports the tenant's existing DNS records, checks status on a schedule, gives a 72-hour grace period when nameservers are lost, and offers an operator-only shortcut for subdomains of your own zones. The step that connects the domain to the app is pluggable: proxied origin records, or an R2 custom domain.

The full behaviour is described in [`docs/SPEC.md`](docs/SPEC.md).

## Install

```jsonc
// composer.json of the app
"repositories": [
    { "type": "vcs", "url": "git@github.com:vanishmentthisworlda/laravel-custom-domains.git" }
    // local development instead:  { "type": "path", "url": "../../packages/cloudflare-custom-domains" }
],
```

```bash
composer require vanishmentthisworlda/laravel-custom-domains
php artisan migrate
php artisan vendor:publish --tag=custom-domains-config   # optional
php artisan custom-domains:preflight                      # run on every deploy
```

```dotenv
CUSTOM_DOMAINS_CLOUDFLARE_TOKEN=...      # scoped token: Zone:Edit, DNS:Edit, Zone Settings:Edit, zone create (+ R2 Storage:Edit for r2)
CUSTOM_DOMAINS_CLOUDFLARE_ACCOUNT_ID=...
CUSTOM_DOMAINS_ORIGIN_IPV4=203.0.113.10  # or CUSTOM_DOMAINS_ORIGIN_CNAME=origin.myapp.com
CUSTOM_DOMAINS_RESERVED_HOSTS=myapp.com,panel.myapp.com
```

The package registers its own scheduled jobs: `custom-domains:check` every 5 minutes and a weekly refresh of the Public Suffix List. Your app only needs a scheduler and a queue worker running.

## Use

```php
use Vanishment\CustomDomains\Concerns\HasCustomDomains;
use Vanishment\CustomDomains\Facades\CustomDomains;

class Brand extends Model { use HasCustomDomains; }

// Who counts as the operator is the app's decision:
Gate::define('custom-domains.operate', fn (User $u) => $u->is_platform_admin);

$plan = CustomDomains::preview($brand, 'shop.example.com', $user);
// $plan->needsAcknowledgement(), $plan->apex, $plan->warning() -> show it, ask for confirmation

$domain = CustomDomains::add($brand, 'shop.example.com', $user, acknowledgeNameserverChange: $request->boolean('acknowledge'));
$domain->present();   // JSON for the UI: status, label, message, nameservers, serving

CustomDomains::checkNow($domain);                  // rate-limited
CustomDomains::scannedRecords($apex);              // records found by Cloudflare's DNS scan
CustomDomains::reviewScannedRecords($apex, ['id1'], ['id2']);   // accept ids, reject ids
CustomDomains::replaceConflictingRecords($apex);   // tenant confirmed replacing an imported A/CNAME
CustomDomains::retry($domain);
CustomDomains::remove($domain);

CustomDomains::ownerFor($request->getHost());      // cached; only serving domains
Route::middleware('custom-domains:required')->group(...);   // binds the owner; 404 for unknown hosts
```

Exceptions: `DomainRefused` (`->reason` is a `Reason` enum with a user-safe `message()`) and `AcknowledgementRequired`.

Events: `DomainActivated` (also fires on recovery), `DomainDelegationLost`, `DomainFailed` (with `$reason`).

### Who can add what

| Situation | Result |
|---|---|
| New apex, or a subdomain of a new apex | A zone is created for the apex. **Requires confirmation.** The subdomain connects once the apex is active |
| Subdomain of an apex this owner already added | One DNS record, no confirmation |
| Subdomain of another tenant's apex, or of a zone this package doesn't manage | Refused with a neutral message (`Unavailable`) |
| Operator (Gate), subdomain under any **active** zone in the account | One DNS record. Refused if a record with that name already exists. Removing it deletes only the record, never the zone |
| Domain already on another Cloudflare account (error 1061) | Fails with `in_another_account`; the message tells the user what to do |

### Drivers

- `origin` (default): proxied A/AAAA records (or a CNAME) for the hostname, plus `www.` for apexes (`drivers.origin.www`). An existing A/AAAA/CNAME with the same name is never overwritten unless `replaceConflictingRecords()` was called.
- `r2`: attaches an R2 custom domain to the bucket returned by `CustomDomains::resolveR2BucketUsing(fn (CustomDomain $d) => 'bucket')`. The domain becomes active once Cloudflare reports both ownership and SSL as active.
- Custom: `CustomDomains::extend('name', fn () => new MyDriver)`, implementing `Drivers\Driver`.

### Migrating an existing app

Write a one-off command that calls `CustomDomains::adopt($owner, [...])` for each existing domain, passing `hostname`, `cloudflare_zone_id`, `nameservers`, `record_ids`, `status`, `parent_id` and so on. It makes no Cloudflare calls, so live customers never have to change their nameservers again.

## Tests

```bash
vendor/bin/pest
# optional live check: CF_LIVE_TEST_TOKEN, CF_LIVE_TEST_ACCOUNT, CF_LIVE_TEST_ZONE
```

## Known limits

- Your Cloudflare plan may cap the number of zones in the account. `preflight` shows the count, but the package doesn't enforce any limit.
- The DNS scan finds most records, not all of them. Tenants must review the list before switching nameservers.
- The request body for accepting scanned records follows Cloudflare's documented `accepts`/`rejects` shape. Only the faked tests cover it, so confirm it with a live run before relying on it.
- The package declares PHP 8.2 support, but the test suite runs on PHP 8.3 and later because Pest 4 requires it.
