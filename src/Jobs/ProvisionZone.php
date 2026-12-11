<?php

namespace Vanishment\CustomDomains\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Lifecycle;
use Vanishment\CustomDomains\Models\CustomDomain;

class ProvisionZone implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public bool $deleteWhenMissingModels = true;

    public function __construct(public CustomDomain $domain)
    {
        $this->onConnection(config('custom-domains.queue.connection'));
        $this->onQueue(config('custom-domains.queue.queue'));
    }

    public function handle(Lifecycle $lifecycle): void
    {
        $lifecycle->provision($this->domain);
    }

    public function failed(?Throwable $e): void
    {
        app(Lifecycle::class)->fail($this->domain->fresh() ?? $this->domain, Reason::CloudflareError, releaseZone: false);
    }
}
