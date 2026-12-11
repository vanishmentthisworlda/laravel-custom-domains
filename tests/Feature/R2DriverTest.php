<?php

use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Facades\CustomDomains;

beforeEach(function () {
    cf();
    config(['custom-domains.driver' => 'r2']);
    CustomDomains::resolveR2BucketUsing(fn ($domain) => 'brand-'.$domain->owner_id);
});

it('attaches an R2 custom domain and becomes active only when ownership and SSL are active', function () {
    cf()->addZone('example.com', 'active');   // operator-owned zone, as in a CDN app
    $domain = CustomDomains::add(tenant(), 'assets.cdn.example.com', operator());

    expect($domain->status)->toBe(DomainStatus::AwaitingNameservers)
        ->and(cf()->r2)->toHaveKey('brand-1|assets.cdn.example.com');

    cf()->r2Status('brand-1', 'assets.cdn.example.com', 'active', 'active');
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::Active)
        ->and(cf()->recordsIn('example.com'))->toBeEmpty();
});

it('fails when R2 reports an ownership error', function () {
    cf()->addZone('example.com', 'active');
    $domain = CustomDomains::add(tenant(), 'assets.cdn.example.com', operator());

    cf()->r2Status('brand-1', 'assets.cdn.example.com', 'blocked', 'pending');
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::Failed);
});

it('detaches the R2 custom domain on removal, even when the zone is deleted', function () {
    $owner = tenant();
    $apex = CustomDomains::add($owner, 'example.com', acknowledgeNameserverChange: true);
    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    expect(cf()->r2)->toHaveKey('brand-1|example.com');

    CustomDomains::remove($apex->refresh());

    expect(cf()->r2)->toBeEmpty()->and(cf()->zones)->toBeEmpty();
});

it('never binds the apex to the bucket when only a subdomain was requested', function () {
    $owner = tenant();
    $sub = CustomDomains::add($owner, 'cdn.example.com', acknowledgeNameserverChange: true);
    $apex = $sub->parent;

    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    // The apex only carries the zone: it is connected without an R2 domain of its own,
    // so the owner's website on example.com is left alone.
    expect(cf()->r2)->not->toHaveKey('brand-1|example.com')
        ->and(cf()->r2)->toHaveKey('brand-1|cdn.example.com')
        ->and($apex->refresh()->status)->toBe(DomainStatus::Active)
        ->and($apex->present()['nameservers'])->toBe(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']);

    expect($sub->refresh()->status_reason)->toBe(Reason::Attaching);

    // The scheduled check (no --all) must still pick up a child whose R2 SSL is pending.
    cf()->r2Status('brand-1', 'cdn.example.com', 'active', 'active');
    $this->artisan('custom-domains:check');

    expect($sub->refresh()->status)->toBe(DomainStatus::Active)
        ->and(CustomDomains::ownerFor('cdn.example.com')?->is($owner))->toBeTrue();

    CustomDomains::remove($apex->refresh());

    expect(cf()->zones)->toBeEmpty()
        ->and(cf()->r2)->toBeEmpty();
});

it('still binds an apex the owner asked for', function () {
    CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);
    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    expect(cf()->r2)->toHaveKey('brand-1|example.com');
});
