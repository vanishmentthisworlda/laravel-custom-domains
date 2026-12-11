<?php

namespace Vanishment\CustomDomains;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Vanishment\CustomDomains\Cloudflare\Client;
use Vanishment\CustomDomains\Drivers\Driver;
use Vanishment\CustomDomains\Drivers\OriginDriver;
use Vanishment\CustomDomains\Drivers\R2BucketResolver;
use Vanishment\CustomDomains\Drivers\R2Driver;
use Vanishment\CustomDomains\Models\CustomDomain;

class DriverManager
{
    /** @var array<string, Closure(): Driver> */
    protected array $custom = [];

    /** @var array<string, Driver> */
    protected array $resolved = [];

    protected ?Closure $r2BucketResolver = null;

    public function __construct(protected Client $cloudflare) {}

    public function driver(?string $name = null): Driver
    {
        $name ??= (string) config('custom-domains.driver', 'origin');

        return $this->resolved[$name] ??= match (true) {
            isset($this->custom[$name]) => ($this->custom[$name])(),
            $name === 'origin' => new OriginDriver($this->cloudflare, (array) config('custom-domains.drivers.origin', [])),
            $name === 'r2' => new R2Driver($this->cloudflare, $this->r2BucketResolver()),
            default => throw new InvalidArgumentException("Unknown custom-domains driver [{$name}]."),
        };
    }

    public function extend(string $name, Closure $factory): void
    {
        $this->custom[$name] = $factory;
        unset($this->resolved[$name]);
    }

    public function resolveR2BucketUsing(Closure $resolver): void
    {
        $this->r2BucketResolver = $resolver;
        unset($this->resolved['r2']);
    }

    protected function r2BucketResolver(): Closure
    {
        if ($this->r2BucketResolver) {
            return $this->r2BucketResolver;
        }

        $class = config('custom-domains.drivers.r2.bucket_resolver');

        if ($class) {
            $resolver = app($class);
            if (! $resolver instanceof R2BucketResolver) {
                throw new RuntimeException("{$class} must implement ".R2BucketResolver::class);
            }

            return fn (CustomDomain $domain) => $resolver->bucketFor($domain);
        }

        return fn () => throw new RuntimeException('Configure custom-domains.drivers.r2.bucket_resolver or call CustomDomains::resolveR2BucketUsing().');
    }
}
