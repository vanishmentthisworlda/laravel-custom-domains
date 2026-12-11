<?php

use Vanishment\CustomDomains\Facades\CustomDomains;
use Vanishment\CustomDomains\Support\Hostname;

beforeEach(fn () => cf());

it('normalises hostnames and derives the apex from the Public Suffix List', function (string $input, ?string $host, ?string $apex) {
    $normalized = Hostname::normalize($input);

    expect($normalized)->toBe($host)
        ->and($normalized ? Hostname::apex($normalized) : null)->toBe($apex);
})->with([
    ['Example.COM.', 'example.com', 'example.com'],
    ['https://shop.example.com:8443/a?b', 'shop.example.com', 'example.com'],
    ['*.example.com', 'example.com', 'example.com'],
    ['a.b.example.co.uk', 'a.b.example.co.uk', 'example.co.uk'],
    ['shop.example.com.au', 'shop.example.com.au', 'example.com.au'],
    ['user.github.io', 'user.github.io', 'github.io'],          // private suffixes ignored: zone is github.io
    ['bücher.de', 'xn--bcher-kva.de', 'xn--bcher-kva.de'],
    ['under_score.com', null, null],
]);

it('lets the tenant review and import scanned DNS records', function () {
    $domain = CustomDomains::add(tenant(), 'example.com', acknowledgeNameserverChange: true);
    cf()->scan[$domain->cloudflare_zone_id] = [
        ['id' => 'mx1', 'type' => 'MX', 'name' => 'example.com', 'content' => 'mail.example.com', 'priority' => 10],
        ['id' => 'junk', 'type' => 'A', 'name' => 'old.example.com', 'content' => '198.51.100.1'],
    ];

    expect(CustomDomains::scannedRecords($domain))->toHaveCount(2);

    CustomDomains::reviewScannedRecords($domain, ['mx1'], ['junk']);

    expect(collect(cf()->recordsIn('example.com'))->pluck('id')->all())->toBe(['mx1'])
        ->and($domain->refresh()->scanned_records)->toBe([]);
});

it('preflight passes with valid config and reports zone count', function () {
    cf()->addZone('one.com');

    $this->artisan('custom-domains:preflight')
        ->expectsOutputToContain('zones in account: 1')
        ->assertSuccessful();
});

it('preflight proves DNS edit with a write test that cleans up after itself', function () {
    cf()->addZone('test-zone.com');

    $this->artisan('custom-domains:preflight', ['--write-test' => 'test-zone.com'])->assertSuccessful();

    expect(cf()->recordsIn('test-zone.com'))->toBeEmpty()
        ->and(cf()->called('POST', '#dns_records$#'))->toBe(1);
});

it('preflight fails when configuration is missing', function () {
    config(['custom-domains.cloudflare.token' => null, 'custom-domains.drivers.origin.ipv4' => null]);
    app()->forgetInstance(\Vanishment\CustomDomains\Cloudflare\Client::class);

    $this->artisan('custom-domains:preflight')->assertFailed();
});
