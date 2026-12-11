<?php

namespace Vanishment\CustomDomains\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Vanishment\CustomDomains\Concerns\HasCustomDomains;
use Vanishment\CustomDomains\CustomDomainsServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CustomDomainsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('custom-domains.cloudflare.token', 'test-token');
        $app['config']->set('custom-domains.cloudflare.account_id', 'acct123');
        $app['config']->set('custom-domains.drivers.origin.ipv4', '203.0.113.10');
        $app['config']->set('custom-domains.reserved_hosts', ['panel.myapp.com']);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_operator')->default(false);
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('custom-domains.operate', fn (User $user) => $user->is_operator);
    }
}

class Tenant extends Model
{
    use HasCustomDomains;

    public $timestamps = false;

    protected $guarded = [];
}

class User extends Authenticatable
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['is_operator' => 'boolean'];
}
