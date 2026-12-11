<?php

namespace Vanishment\CustomDomains\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\DriverManager;
use Vanishment\CustomDomains\Models\CustomDomain;

/**
 * Removes remote resources for domains that were already deleted from the database.
 * Works from attribute snapshots so retries don't depend on rows that no longer exist.
 */
class ReleaseRemote implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public array $backoff = [30, 120, 600, 1800];

    /**
     * @param  array<int, array{attributes: array, delete_zone: bool}>  $snapshots
     */
    public function __construct(public array $snapshots)
    {
        $this->onConnection(config('custom-domains.queue.connection'));
        $this->onQueue(config('custom-domains.queue.queue'));
    }

    public function handle(Client $cloudflare, DriverManager $drivers): void
    {
        foreach ($this->snapshots as $snapshot) {
            $domain = (new CustomDomain)->newFromBuilder($snapshot['attributes']);
            $driver = $drivers->driver($domain->driver);

            if ($snapshot['delete_zone'] && $domain->cloudflare_zone_id) {
                if (! $driver->diesWithZone()) {
                    $driver->detach($domain);
                }
                $cloudflare->deleteZone($domain->cloudflare_zone_id);

                continue;
            }

            $driver->detach($domain);
        }
    }
}
