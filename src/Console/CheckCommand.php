<?php

namespace Vanishment\CustomDomains\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Vanishment\CustomDomains\Enums\DomainMode;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Jobs\CheckDomain;
use Vanishment\CustomDomains\Models\CustomDomain;

class CheckCommand extends Command
{
    protected $signature = 'custom-domains:check {--all : Also re-check active domains checked recently}';

    protected $description = 'Queue status checks for custom domains (zones and operator-zone records).';

    public function handle(): int
    {
        $activeEvery = (int) config('custom-domains.schedule.active_check_minutes', 60);
        $count = 0;

        CustomDomain::query()
            ->whereIn('status', DomainStatus::watched())
            ->where(fn (Builder $q) => $q
                // Children follow their parent's transitions, so mostly roots are polled...
                ->where(fn (Builder $q) => $q
                    ->whereNull('parent_id')
                    ->where(fn (Builder $q) => $q->where('mode', DomainMode::Zone)->orWhereNotNull('cloudflare_zone_id'))
                    ->when(! $this->option('all'), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                        ->where('status', '!=', DomainStatus::Active)
                        ->orWhereNull('last_checked_at')
                        ->orWhere('last_checked_at', '<', now()->subMinutes($activeEvery)))))
                // ...plus children whose own driver is still connecting (e.g. R2 SSL): an
                // already-active parent never cascades to them again.
                ->orWhere(fn (Builder $q) => $q
                    ->whereNotNull('parent_id')
                    ->where('status', DomainStatus::AwaitingNameservers)
                    ->where('status_reason', Reason::Attaching)))
            ->eachById(function (CustomDomain $domain) use (&$count) {
                CheckDomain::dispatch($domain);
                $count++;
            });

        $this->info("Queued {$count} check(s).");

        return self::SUCCESS;
    }
}
