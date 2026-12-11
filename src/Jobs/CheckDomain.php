<?php

namespace Vanishment\CustomDomains\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;
use Vanishment\CustomDomains\Lifecycle;
use Vanishment\CustomDomains\Models\CustomDomain;

class CheckDomain implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $uniqueFor = 240;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public CustomDomain $domain)
    {
        $this->onConnection(config('custom-domains.queue.connection'));
        $this->onQueue(config('custom-domains.queue.queue'));
    }

    public function uniqueId(): string
    {
        return $this->domain->getKey();
    }

    public function handle(Lifecycle $lifecycle): void
    {
        $lifecycle->check($this->domain);
    }

    public function failed(?Throwable $e): void
    {
        // A transient Cloudflare error during a check must not fail a working domain;
        // the next scheduled check tries again.
        Log::warning("custom-domains: check failed for {$this->domain->hostname}: ".$e?->getMessage());
    }
}
