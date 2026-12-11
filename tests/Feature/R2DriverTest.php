<?php

use Vanishment\CustomDomains\Enums\DomainStatus;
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
