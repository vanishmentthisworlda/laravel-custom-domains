<?php

use Illuminate\Support\Facades\Event;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Events\DomainActivated;
use Vanishment\CustomDomains\Events\DomainFailed;
use Vanishment\CustomDomains\Exceptions\AcknowledgementRequired;
use Vanishment\CustomDomains\Facades\CustomDomains;
use Vanishment\CustomDomains\Models\CustomDomain;

beforeEach(fn () => cf());

it('refuses to create a zone without the nameserver acknowledgement', function () {
    expect(fn () => CustomDomains::add(tenant(), 'example.com'))
        ->toThrow(AcknowledgementRequired::class, 'This moves the nameservers for example.com');

    expect(CustomDomain::count())->toBe(0)
        ->and(cf()->zones)->toBeEmpty();
});

it('previews the apex whose nameservers must move, without creating anything', function () {
    $plan = CustomDomains::preview(tenant(), 'https://Shop.Example.co.uk/path');

    expect($plan->toArray())->toMatchArray([
        'action' => 'zone',
        'hostname' => 'shop.example.co.uk',
        'apex' => 'example.co.uk',
        'kind' => 'subdomain',
        'needs_acknowledgement' => true,
    ])->and($plan->warning())->toContain('example.co.uk');

    expect(cf()->zones)->toBeEmpty();
});

it('creates the zone, sets SSL, triggers the DNS scan and returns nameservers', function () {
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);

    expect($domain->status)->toBe(DomainStatus::AwaitingNameservers)
        ->and($domain->nameservers)->toBe(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'])
        ->and($domain->nameservers_acknowledged_at)->not->toBeNull()
        ->and(cf()->zoneNamed('example.com')['status'])->toBe('pending')
        ->and(cf()->called('PATCH', '#settings/ssl$#'))->toBe(1)
        ->and(cf()->called('POST', '#dns_records/scan/trigger$#'))->toBe(1);
});

it('activates once nameservers move: points apex and www at the origin and fires DomainActivated', function () {
    Event::fake([DomainActivated::class]);
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);

    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check')->assertSuccessful();

    $domain->refresh();
    expect($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->activated_at)->not->toBeNull();

    $records = collect(cf()->recordsIn('example.com'));
    expect($records->pluck('name')->sort()->values()->all())->toBe(['example.com', 'www.example.com'])
        ->and($records->every(fn ($r) => $r['type'] === 'A' && $r['proxied'] === true && $r['content'] === '203.0.113.10'))->toBeTrue();

    Event::assertDispatched(DomainActivated::class, fn ($e) => $e->domain->is($domain));
});

it('skips www when disabled and uses a CNAME target when configured', function () {
    config(['custom-domains.drivers.origin.www' => false, 'custom-domains.drivers.origin.cname' => 'origin.myapp.com']);
    CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);
    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    expect(cf()->recordsIn('example.com'))->toHaveCount(1)
        ->and(cf()->recordsIn('example.com')[0])->toMatchArray(['type' => 'CNAME', 'name' => 'example.com', 'content' => 'origin.myapp.com']);
});

it('derives the apex for a subdomain and attaches it once the apex connects', function () {
    $owner = tenant();
    $sub = CustomDomains::add($owner, 'shop.example.com', acknowledgeNameserverChange: true);

    expect($sub->status)->toBe(DomainStatus::AwaitingNameservers)
        ->and($sub->status_reason)->toBe(Reason::WaitingForApex)
        ->and($sub->parent->hostname)->toBe('example.com')
        ->and($owner->customDomains()->count())->toBe(2);

    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    expect($sub->refresh()->status)->toBe(DomainStatus::Active)
        ->and(collect(cf()->recordsIn('example.com'))->pluck('name'))->toContain('shop.example.com');
});

it('adds a subdomain under an already-connected apex as one record, without acknowledgement', function () {
    $owner = tenant();
    CustomDomains::add($owner, 'example.com', acknowledgeNameserverChange: true);
    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');
    $zonesBefore = count(cf()->zones);

    $blog = CustomDomains::add($owner, 'blog.example.com');

    expect($blog->status)->toBe(DomainStatus::Active)
        ->and(count(cf()->zones))->toBe($zonesBefore)
        ->and(collect(cf()->recordsIn('example.com'))->where('name', 'blog.example.com'))->toHaveCount(1);
});

it('releases the zone when nameservers are not changed within the window', function () {
    Event::fake([DomainFailed::class]);
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);

    $this->travel(49)->hours();
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::Failed)
        ->and($domain->status_reason)->toBe(Reason::DelegationWindowExpired)
        ->and($domain->cloudflare_zone_id)->toBeNull()
        ->and(cf()->zones)->toBeEmpty();
    Event::assertDispatched(DomainFailed::class, fn ($e) => $e->reason === Reason::DelegationWindowExpired);
});

it('keeps the zone while still inside the window', function () {
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);

    $this->travel(47)->hours();
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::AwaitingNameservers)
        ->and(cf()->zones)->toHaveCount(1);
});

it('tells the user to remove the domain from another Cloudflare account (error 1061)', function () {
    cf()->foreignZones = ['taken.com'];
    $domain = CustomDomains::add(tenant(), 'taken.com', acknowledgeNameserverChange: true);

    expect($domain->status)->toBe(DomainStatus::Failed)
        ->and($domain->status_reason)->toBe(Reason::InAnotherAccount)
        ->and($domain->present()['message'])->toContain('another Cloudflare account');
});

it('adopts the zone it created itself when a provisioning job is retried', function () {
    $owner = tenant();
    $domain = CustomDomains::adopt($owner, [
        'hostname' => 'example.com', 'status' => DomainStatus::Pending, 'zone_requested_at' => now()->subMinute(),
    ]);
    cf()->addZone('example.com', 'pending');   // created before the crash

    app(\Vanishment\CustomDomains\Lifecycle::class)->provision($domain);

    expect($domain->refresh()->status)->toBe(DomainStatus::AwaitingNameservers)
        ->and($domain->cloudflare_zone_id)->toBe(cf()->zoneNamed('example.com')['id'])
        ->and(cf()->zones)->toHaveCount(1);
});

it('retries a failed domain', function () {
    cf()->foreignZones = ['example.com'];
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);
    expect($domain->status)->toBe(DomainStatus::Failed);

    cf()->foreignZones = [];
    CustomDomains::retry($domain);

    expect($domain->refresh()->status)->toBe(DomainStatus::AwaitingNameservers);
});
