<?php

use Illuminate\Support\Facades\Route;
use Vanishment\CustomDomains\Enums\DomainMode;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Facades\CustomDomains;
use Vanishment\CustomDomains\Models\CustomDomain;

beforeEach(fn () => cf());

function activeApex(string $apex, $owner): CustomDomain
{
    $domain = CustomDomains::add($owner, $apex, acknowledgeNameserverChange: true);
    cf()->setZoneStatus($apex, 'active');
    test()->artisan('custom-domains:check');

    return $domain->refresh();
}

it('removing an apex deletes its subdomains and releases the zone', function () {
    $owner = tenant();
    $apex = activeApex('example.com', $owner);
    CustomDomains::add($owner, 'shop.example.com');

    CustomDomains::remove($apex);

    expect(CustomDomain::count())->toBe(0)
        ->and(cf()->zones)->toBeEmpty()
        ->and(cf()->called('DELETE', '#dns_records#'))->toBe(0);   // records died with the zone
});

it('removing a subdomain deletes only its record', function () {
    $owner = tenant();
    activeApex('example.com', $owner);
    $sub = CustomDomains::add($owner, 'shop.example.com');

    CustomDomains::remove($sub);

    expect(cf()->zones)->toHaveCount(1)
        ->and(collect(cf()->recordsIn('example.com'))->pluck('name'))->not->toContain('shop.example.com')
        ->and(collect(cf()->recordsIn('example.com'))->pluck('name'))->toContain('example.com');
});

it('removing an operator record never deletes the operator zone', function () {
    cf()->addZone('mybrand.com', 'active');
    cf()->addRecord('mybrand.com', 'MX', 'mybrand.com', 'mail.mybrand.com');
    $domain = CustomDomains::add(tenant(), 'qwe.mybrand.com', operator());

    CustomDomains::remove($domain);

    expect(cf()->zoneNamed('mybrand.com'))->not->toBeNull()
        ->and(collect(cf()->recordsIn('mybrand.com'))->pluck('type')->all())->toBe(['MX']);
});

it('resolves only serving hosts to their owner, and forgets the cache on change', function () {
    $owner = tenant();
    $apex = CustomDomains::add($owner, 'example.com', acknowledgeNameserverChange: true);

    expect(CustomDomains::ownerFor('example.com'))->toBeNull();

    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    expect(CustomDomains::ownerFor('EXAMPLE.com:443')?->is($owner))->toBeTrue()
        ->and(CustomDomains::ownerFor('unknown.com'))->toBeNull();

    CustomDomains::remove($apex->refresh());
    expect(CustomDomains::ownerFor('example.com'))->toBeNull();
});

it('middleware binds the owner and can require a custom domain', function () {
    $owner = tenant('Acme');
    activeApex('example.com', $owner);

    Route::get('/who', fn () => request()->attributes->get('custom_domain_owner')?->name ?? 'none')->middleware('custom-domains');
    Route::get('/must', fn () => 'ok')->middleware('custom-domains:required');

    $this->get('http://example.com/who')->assertSee('Acme');
    $this->get('http://other.test/who')->assertSee('none');
    $this->get('http://other.test/must')->assertNotFound();
    $this->get('http://example.com/must')->assertOk();
});

it('adopts existing domains without calling Cloudflare', function () {
    $owner = tenant();
    $calls = count(cf()->calls);

    $domain = CustomDomains::adopt($owner, [
        'hostname' => 'Legacy.com',
        'cloudflare_zone_id' => 'abc123',
        'nameservers' => ['x.ns.cloudflare.com'],
    ]);

    expect($domain->hostname)->toBe('legacy.com')
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and(count(cf()->calls))->toBe($calls)
        ->and(CustomDomains::ownerFor('legacy.com')?->is($owner))->toBeTrue();
});

it('adopts an apex on an operator zone as a record, so removing it never deletes the zone', function () {
    cf()->addZone('operator.com', 'active');
    $zoneId = array_key_first(cf()->zones);

    // No nameservers: the package did not create this zone, the operator owns it.
    $domain = CustomDomains::adopt(tenant(), ['hostname' => 'operator.com', 'cloudflare_zone_id' => $zoneId, 'via_operator' => true]);

    expect($domain->mode)->toBe(DomainMode::Record)
        ->and($domain->ownsZone())->toBeFalse();

    CustomDomains::remove($domain);

    expect(cf()->zones)->toHaveKey($zoneId);
});

it('adopts an apex as a zone row when the nameservers prove the package created it, and respects an explicit mode', function () {
    $zoneRow = CustomDomains::adopt(tenant(), ['hostname' => 'legacy.com', 'cloudflare_zone_id' => 'abc', 'nameservers' => ['x.ns.cloudflare.com']]);
    $explicit = CustomDomains::adopt(tenant(), ['hostname' => 'other.com', 'mode' => DomainMode::Zone]);
    $sub = CustomDomains::adopt(tenant(), ['hostname' => 'cdn.third.com', 'nameservers' => ['x.ns.cloudflare.com']]);

    expect($zoneRow->mode)->toBe(DomainMode::Zone)
        ->and($explicit->mode)->toBe(DomainMode::Zone)
        ->and($sub->mode)->toBe(DomainMode::Record);
});

it('presents a JSON-ready shape for the UI', function () {
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);

    expect($domain->present())->toMatchArray([
        'hostname' => 'example.com',
        'status' => 'awaiting_nameservers',
        'status_label' => 'Waiting for nameservers',
        'nameservers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'],
        'serving' => false,
    ])->and($domain->present())->not->toHaveKey('record_ids');
});
