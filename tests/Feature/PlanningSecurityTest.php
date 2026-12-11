<?php

use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Exceptions\DomainRefused;
use Vanishment\CustomDomains\Facades\CustomDomains;
use Vanishment\CustomDomains\Models\CustomDomain;

beforeEach(fn () => cf());

function refusal(callable $add): ?Reason
{
    try {
        $add();
    } catch (DomainRefused $e) {
        return $e->reason;
    }

    return null;
}

function connectedApex(string $apex, $owner = null): CustomDomain
{
    $domain = CustomDomains::add($owner ?? tenant(), $apex, acknowledgeNameserverChange: true);
    cf()->setZoneStatus($apex, 'active');
    test()->artisan('custom-domains:check');

    return $domain->refresh();
}

it('rejects invalid hostnames and bare public suffixes', function (string $input, Reason $reason) {
    expect(refusal(fn () => CustomDomains::add(tenant(), $input, acknowledgeNameserverChange: true)))->toBe($reason);
})->with([
    ['not a domain', Reason::InvalidHostname],
    ['localhost', Reason::InvalidHostname],
    ['-bad-.com', Reason::InvalidHostname],
    ['co.uk', Reason::NotRegistrable],
]);

it('refuses the app\'s reserved hosts and their apex', function (string $host) {
    expect(refusal(fn () => CustomDomains::add(tenant(), $host, acknowledgeNameserverChange: true)))->toBe(Reason::Unavailable);
})->with(['panel.myapp.com', 'x.panel.myapp.com', 'myapp.com']);

it('keeps hostnames unique across tenants with a neutral message', function () {
    CustomDomains::add(tenant('A'), 'example.com', acknowledgeNameserverChange: true);

    expect(refusal(fn () => CustomDomains::add(tenant('B'), 'example.com', acknowledgeNameserverChange: true)))->toBe(Reason::Unavailable);
});

it('tells the same owner it already added the domain', function () {
    $owner = tenant();
    CustomDomains::add($owner, 'example.com', acknowledgeNameserverChange: true);

    expect(refusal(fn () => CustomDomains::add($owner, 'example.com', acknowledgeNameserverChange: true)))->toBe(Reason::AlreadyAdded);
});

it('stops a tenant from adding a subdomain under another tenant\'s apex', function () {
    connectedApex('example.com', tenant('Owner'));

    expect(refusal(fn () => CustomDomains::add(tenant('Attacker'), 'evil.example.com', member(), true)))->toBe(Reason::Unavailable)
        ->and(collect(cf()->recordsIn('example.com'))->where('name', 'evil.example.com'))->toBeEmpty();
});

it('stops a tenant from adding a subdomain under an operator zone it does not manage', function () {
    cf()->addZone('mybrand.com', 'active');

    expect(refusal(fn () => CustomDomains::add(tenant(), 'shop.mybrand.com', member(), true)))->toBe(Reason::Unavailable)
        ->and(refusal(fn () => CustomDomains::add(tenant(), 'mybrand.com', member(), true)))->toBe(Reason::Unavailable)
        ->and(cf()->recordsIn('mybrand.com'))->toBeEmpty();
});

it('lets the operator add a subdomain under any active zone as one record, no apex flow', function () {
    cf()->addZone('mybrand.com', 'active');

    $domain = CustomDomains::add(tenant(), 'qwe.mybrand.com', operator());

    expect($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->via_operator)->toBeTrue()
        ->and($domain->nameservers_acknowledged_at)->toBeNull()
        ->and(cf()->zones)->toHaveCount(1)
        ->and(collect(cf()->recordsIn('mybrand.com'))->pluck('name')->all())->toBe(['qwe.mybrand.com']);
});

it('refuses the operator shortcut when a record with that name already exists', function () {
    cf()->addZone('mybrand.com', 'active');
    cf()->addRecord('mybrand.com', 'TXT', 'qwe.mybrand.com', 'keep me');

    expect(refusal(fn () => CustomDomains::add(tenant(), 'qwe.mybrand.com', operator())))->toBe(Reason::RecordExists)
        ->and(cf()->recordsIn('mybrand.com'))->toHaveCount(1);
});

it('refuses the operator shortcut on a zone that is not active yet', function () {
    cf()->addZone('mybrand.com', 'pending');

    expect(refusal(fn () => CustomDomains::add(tenant(), 'qwe.mybrand.com', operator())))->toBe(Reason::ZoneNotActive);
});

it('lets the operator attach under a tenant\'s active apex, and then blocks the tenant from removing the apex', function () {
    $apex = connectedApex('example.com', tenant('Customer'));

    CustomDomains::add(tenant('Platform'), 'promo.example.com', operator());

    expect(refusal(fn () => CustomDomains::remove($apex)))->toBe(Reason::HasForeignSubdomains);
});

it('does not treat a missing actor as the operator', function () {
    cf()->addZone('mybrand.com', 'active');

    expect(refusal(fn () => CustomDomains::add(tenant(), 'qwe.mybrand.com')))->toBe(Reason::Unavailable);
});
