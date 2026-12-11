---
name: custom-domains
description: Use when adding, removing, checking or serving tenant custom domains (Cloudflare zones, nameservers, operator subdomains) with vanishmentthisworlda/laravel-custom-domains.
---

# Tenant custom domains

This app connects tenant domains through `vanishmentthisworlda/laravel-custom-domains`. Use the package rather than calling Cloudflare from app code.

The full API, planning rules, statuses and reasons are in `vendor/vanishmentthisworlda/laravel-custom-domains/docs/USAGE.md`. Read it before writing domain code.

Core loop:

```php
use Vanishment\CustomDomains\Facades\CustomDomains;

$plan = CustomDomains::preview($owner, $hostname, $user);          // throws DomainRefused
// if $plan->needsAcknowledgement(): show $plan->warning() and a checkbox
$domain = CustomDomains::add($owner, $hostname, $user, acknowledgeNameserverChange: $acknowledged);
$domain->present();                                                 // JSON for the UI
CustomDomains::ownerFor($request->getHost());                       // or middleware 'custom-domains[:required]'
```

Rules the app must keep:
- Show `$e->reason->message()` for a `DomainRefused`. It is deliberately neutral.
- Define `Gate::define('custom-domains.operate', ...)`. Only users passing that Gate get the operator shortcut.
- Keep a queue worker and the scheduler running. The package schedules `custom-domains:check` itself.
- Run `php artisan custom-domains:preflight` on deploy.
