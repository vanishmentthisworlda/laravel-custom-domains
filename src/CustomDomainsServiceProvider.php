<?php

namespace Vanishment\CustomDomains;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\Console\CheckCommand;
use Vanishment\CustomDomains\Console\PreflightCommand;
use Vanishment\CustomDomains\Console\RefreshPublicSuffixListCommand;
use Vanishment\CustomDomains\Http\Middleware\ResolveCustomDomainOwner;

class CustomDomainsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/custom-domains.php', 'custom-domains');

        $this->app->singleton(Client::class, fn ($app) => new Client(
            $app['config']->get('custom-domains.cloudflare.token'),
            $app['config']->get('custom-domains.cloudflare.account_id'),
            (string) $app['config']->get('custom-domains.cloudflare.base_url', 'https://api.cloudflare.com/client/v4/'),
            (int) $app['config']->get('custom-domains.cloudflare.timeout', 20),
        ));

        $this->app->singleton(DriverManager::class);
        $this->app->singleton(Resolver::class);
        $this->app->singleton(Lifecycle::class);
        $this->app->singleton(CustomDomains::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->app->make(Router::class)->aliasMiddleware('custom-domains', ResolveCustomDomainOwner::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/custom-domains.php' => config_path('custom-domains.php')], 'custom-domains-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'custom-domains-migrations');
            $this->publishes([__DIR__.'/../resources/stubs/CustomDomains.vue' => resource_path('js/components/CustomDomains.vue')], 'custom-domains-vue');

            $this->commands([CheckCommand::class, PreflightCommand::class, RefreshPublicSuffixListCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (! config('custom-domains.schedule.enabled', true)) {
                return;
            }

            $schedule->command('custom-domains:check')
                ->cron((string) config('custom-domains.schedule.check_cron', '*/5 * * * *'))
                ->withoutOverlapping()
                ->onOneServer();

            if (config('custom-domains.schedule.refresh_public_suffix_list', true)) {
                $schedule->command('custom-domains:refresh-psl')->weekly()->onOneServer();
            }
        });
    }
}
