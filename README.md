# laravel-custom-domains

Tenant custom domains on Cloudflare for Laravel 12 and 13. Each tenant domain becomes a **zone in your Cloudflare account**: the tenant moves their nameservers to it, and the package does the rest. That covers:

- a required acknowledgement before any zone is created, and a review of the tenant's existing DNS records
- status checks on a schedule, with a grace period when nameservers are lost
- an operator-only shortcut for subdomains of your own zones
- pluggable connection drivers: origin records or R2

```bash
composer require vanishmentthisworlda/laravel-custom-domains
php artisan migrate && php artisan custom-domains:preflight
```

```php
$plan   = CustomDomains::preview($brand, 'shop.example.com', $user);
$domain = CustomDomains::add($brand, 'shop.example.com', $user, acknowledgeNameserverChange: true);
CustomDomains::ownerFor($request->getHost());
```

| Doc | For |
|---|---|
| [`docs/USAGE.md`](docs/USAGE.md) | Using the package from an app: the full API, config, statuses and reasons |
| [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) | Working on the package: code map, state machine, flows, change recipes |
| [`AGENTS.md`](AGENTS.md) | AI agents: reading order, invariants, maintenance protocol |
| [`docs/SPEC.md`](docs/SPEC.md) | The original requirements and decisions (historical) |

Run the tests with `vendor/bin/pest`. They need no network, because Cloudflare is faked.

## License

MIT. See [`LICENSE`](LICENSE).
