<?php

use Vanishment\CustomDomains\Cloudflare\Client;

/*
 * Opt-in live check against the real Cloudflare API. Runs only when these are set:
 *   CF_LIVE_TEST_TOKEN, CF_LIVE_TEST_ACCOUNT, CF_LIVE_TEST_ZONE (a throwaway zone you own)
 * It creates one TXT record and deletes it again.
 */
it('talks to the real Cloudflare API', function () {
    $client = new Client(getenv('CF_LIVE_TEST_TOKEN'), getenv('CF_LIVE_TEST_ACCOUNT'));
    $zone = $client->findZone(getenv('CF_LIVE_TEST_ZONE'));

    expect($zone)->not->toBeNull()->and($client->verifyToken()['status'])->toBe('active');

    $record = $client->createRecord($zone['id'], [
        'type' => 'TXT', 'name' => '_custom-domains-live.'.$zone['name'], 'content' => 'live-test', 'ttl' => 60,
    ]);
    expect($client->recordsNamed($zone['id'], '_custom-domains-live.'.$zone['name']))->not->toBeEmpty();

    $client->deleteRecord($zone['id'], $record['id']);
    expect($client->recordsNamed($zone['id'], '_custom-domains-live.'.$zone['name']))->toBeEmpty();
})->skip(fn () => ! getenv('CF_LIVE_TEST_TOKEN') || ! getenv('CF_LIVE_TEST_ACCOUNT') || ! getenv('CF_LIVE_TEST_ZONE'), 'live Cloudflare credentials not set');
