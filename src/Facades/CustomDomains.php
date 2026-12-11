<?php

namespace Vanishment\CustomDomains\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Vanishment\CustomDomains\Planning\Plan preview(\Illuminate\Database\Eloquent\Model $owner, string $hostname, ?object $actor = null)
 * @method static \Vanishment\CustomDomains\Models\CustomDomain add(\Illuminate\Database\Eloquent\Model $owner, string $hostname, ?object $actor = null, bool $acknowledgeNameserverChange = false, ?string $driver = null)
 * @method static bool checkNow(\Vanishment\CustomDomains\Models\CustomDomain $domain)
 * @method static \Vanishment\CustomDomains\Models\CustomDomain retry(\Vanishment\CustomDomains\Models\CustomDomain $domain)
 * @method static \Vanishment\CustomDomains\Models\CustomDomain replaceConflictingRecords(\Vanishment\CustomDomains\Models\CustomDomain $domain)
 * @method static void remove(\Vanishment\CustomDomains\Models\CustomDomain $domain)
 * @method static array scannedRecords(\Vanishment\CustomDomains\Models\CustomDomain $domain)
 * @method static void reviewScannedRecords(\Vanishment\CustomDomains\Models\CustomDomain $domain, array $acceptIds, array $rejectIds = [])
 * @method static \Vanishment\CustomDomains\Models\CustomDomain adopt(\Illuminate\Database\Eloquent\Model $owner, array $attributes)
 * @method static \Illuminate\Database\Eloquent\Model|null ownerFor(?string $host)
 * @method static \Vanishment\CustomDomains\Models\CustomDomain|null domainFor(?string $host)
 * @method static bool isOperator(?object $actor)
 * @method static void extend(string $driver, \Closure $factory)
 * @method static void resolveR2BucketUsing(\Closure $resolver)
 *
 * @see \Vanishment\CustomDomains\CustomDomains
 */
class CustomDomains extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Vanishment\CustomDomains\CustomDomains::class;
    }
}
