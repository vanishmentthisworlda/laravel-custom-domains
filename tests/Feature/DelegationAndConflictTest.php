<?php

use Illuminate\Support\Facades\Event;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Events\DomainActivated;
use Vanishment\CustomDomains\Events\DomainDelegationLost;
use Vanishment\CustomDomains\Facades\CustomDomains;
use Vanishment\CustomDomains\Models\CustomDomain;

beforeEach(fn () => cf());

function liveDomain(string $host = 'example.com', $owner = null): CustomDomain
{
    $domain = CustomDomains::add($owner ?? tenant(), $host, acknowledgeNameserverChange: true);
    cf()->setZoneStatus(\Vanishment\CustomDomains\Support\Hostname::apex($host), 'active');
    test()->artisan('custom-domains:check');

    return $domain->refresh();
}

it('keeps serving during the grace period after nameservers move away, then recovers', function () {
    Event::fake([DomainDelegationLost::class, DomainActivated::class]);
    $domain = liveDomain();
    $sub = CustomDomains::add($domain->owner, 'shop.example.com');

    cf()->setZoneStatus('example.com', 'moved');
    $this->artisan('custom-domains:check', ['--all' => true]);

    expect($domain->refresh()->status)->toBe(DomainStatus::DelegationLost)
        ->and($domain->isServing())->toBeTrue()
        ->and($sub->refresh()->status)->toBe(DomainStatus::DelegationLost)
        ->and(CustomDomains::ownerFor('example.com'))->not->toBeNull();
    Event::assertDispatched(DomainDelegationLost::class);

    cf()->setZoneStatus('example.com', 'active');
    $this->travel(10)->hours();
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::Active)
        ->and($sub->refresh()->status)->toBe(DomainStatus::Active)
        ->and($domain->delegation_lost_at)->toBeNull();
    Event::assertDispatchedTimes(DomainActivated::class, 4);   // apex + sub, then both again on recovery
});

it('fails and releases the zone after the grace period', function () {
    $domain = liveDomain();
    $sub = CustomDomains::add($domain->owner, 'shop.example.com');

    cf()->setZoneStatus('example.com', 'moved');
    $this->artisan('custom-domains:check', ['--all' => true]);
    $this->travel(73)->hours();
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::Failed)
        ->and($domain->status_reason)->toBe(Reason::DelegationLost)
        ->and($sub->refresh()->status)->toBe(DomainStatus::Failed)
        ->and($sub->status_reason)->toBe(Reason::ParentFailed)
        ->and(cf()->zones)->toBeEmpty()
        ->and(CustomDomains::ownerFor('example.com'))->toBeNull();
});

it('never deletes an operator zone when an operator record loses its zone', function () {
    cf()->addZone('mybrand.com', 'active');
    $domain = CustomDomains::add(tenant(), 'qwe.mybrand.com', operator());

    cf()->setZoneStatus('mybrand.com', 'moved');
    $this->artisan('custom-domains:check', ['--all' => true]);
    $this->travel(73)->hours();
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::Failed)
        ->and(cf()->zoneNamed('mybrand.com'))->not->toBeNull();
});

it('fails with record_conflict instead of overwriting an imported record, then replaces it once confirmed', function () {
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);
    $old = cf()->addRecord('example.com', 'A', 'example.com', '198.51.100.7');   // imported from the old DNS

    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    expect($domain->refresh()->status)->toBe(DomainStatus::Failed)
        ->and($domain->status_reason)->toBe(Reason::RecordConflict)
        ->and(collect(cf()->recordsIn('example.com'))->pluck('id'))->toContain($old['id']);

    CustomDomains::replaceConflictingRecords($domain);

    expect($domain->refresh()->status)->toBe(DomainStatus::Active)
        ->and(collect(cf()->recordsIn('example.com'))->pluck('id'))->not->toContain($old['id']);
});

it('still connects subdomains when only the apex record conflicts', function () {
    $owner = tenant();
    CustomDomains::add($owner, 'example.com', acknowledgeNameserverChange: true);
    $sub = CustomDomains::add($owner, 'shop.example.com');
    cf()->addRecord('example.com', 'A', 'example.com', '198.51.100.7');

    cf()->setZoneStatus('example.com', 'active');
    $this->artisan('custom-domains:check');

    expect($sub->refresh()->status)->toBe(DomainStatus::Active);
});

it('rate-limits check now and requests an activation check', function () {
    config(['custom-domains.check_now.max_attempts' => 2]);
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);

    expect(CustomDomains::checkNow($domain))->toBeTrue()
        ->and(CustomDomains::checkNow($domain))->toBeTrue()
        ->and(CustomDomains::checkNow($domain))->toBeFalse()
        ->and(cf()->called('PUT', '#activation_check$#'))->toBe(2);
});

it('only polls active domains again after the configured interval', function () {
    liveDomain();
    $before = cf()->called('GET', '#^zones/\w+$#');

    $this->artisan('custom-domains:check');
    expect(cf()->called('GET', '#^zones/\w+$#'))->toBe($before);

    $this->travel(61)->minutes();
    $this->artisan('custom-domains:check');
    expect(cf()->called('GET', '#^zones/\w+$#'))->toBe($before + 1);
});

it('registers its own schedule', function () {
    $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map->command->implode(' ');

    expect($events)->toContain('custom-domains:check')->toContain('custom-domains:refresh-psl');
});
