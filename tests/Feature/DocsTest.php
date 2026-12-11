<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Vanishment\CustomDomains\CustomDomains;
use Vanishment\CustomDomains\Enums\Reason;

/*
 * Keeps the agent docs a trustworthy map of the code (see AGENTS.md, "Maintenance protocol").
 * When one of these fails, update the doc; don't weaken the test.
 */

function doc(string $name): string
{
    return File::get(dirname(__DIR__, 2).'/docs/'.$name);
}

it('lists every src file in the ARCHITECTURE code map', function () {
    $root = dirname(__DIR__, 2);
    $missing = collect(File::allFiles($root.'/src'))
        ->map(fn ($f) => 'src/'.str_replace('\\', '/', $f->getRelativePathname()))
        ->reject(fn ($path) => str_contains(doc('ARCHITECTURE.md'), "`{$path}`"))
        ->values()->all();

    expect($missing)->toBe([]);
});

it('mentions no src file in the code map that no longer exists', function () {
    $root = dirname(__DIR__, 2);
    preg_match_all('#`(src/[\w/]+\.php)`#', doc('ARCHITECTURE.md'), $m);

    $stale = collect($m[1])->unique()->reject(fn ($path) => is_file($root.'/'.$path))->values()->all();

    expect($stale)->toBe([]);
});

it('documents every public facade method in USAGE', function () {
    $missing = collect((new ReflectionClass(CustomDomains::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn ($m) => $m->isConstructor() || $m->getDeclaringClass()->getName() !== CustomDomains::class)
        ->map->getName()
        ->reject(fn ($name) => str_contains(doc('USAGE.md'), $name.'('))
        ->values()->all();

    expect($missing)->toBe([]);
});

it('documents every Reason in USAGE', function () {
    $missing = collect(Reason::cases())
        ->reject(fn ($r) => str_contains(doc('USAGE.md'), "`{$r->value}`"))
        ->map->value->values()->all();

    expect($missing)->toBe([]);
});

it('documents every config key in USAGE', function () {
    $usage = doc('USAGE.md');
    $missing = collect(\Illuminate\Support\Arr::dot(require dirname(__DIR__, 2).'/config/custom-domains.php'))
        ->keys()
        // Table rows may group siblings ("queue.connection, queue.queue" or "ipv4 / ipv6"): match the full key or its leaf.
        ->reject(fn ($key) => str_contains($usage, $key) || str_contains($usage, Str::afterLast($key, '.').'`'))
        ->values()->all();

    expect($missing)->toBe([]);
});
