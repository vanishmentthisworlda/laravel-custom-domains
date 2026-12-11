<?php

use Vanishment\CustomDomains\Tests\Support\FakeCloudflare;
use Vanishment\CustomDomains\Tests\TestCase;
use Vanishment\CustomDomains\Tests\Tenant;
use Vanishment\CustomDomains\Tests\User;

uses(TestCase::class)->in('Feature');

function cf(): FakeCloudflare
{
    return app()->bound(FakeCloudflare::class)
        ? app(FakeCloudflare::class)
        : tap(FakeCloudflare::install(), fn ($fake) => app()->instance(FakeCloudflare::class, $fake));
}

function tenant(string $name = 'Acme'): Tenant
{
    return Tenant::create(['name' => $name]);
}

function operator(): User
{
    return User::create(['is_operator' => true]);
}

function member(): User
{
    return User::create(['is_operator' => false]);
}
