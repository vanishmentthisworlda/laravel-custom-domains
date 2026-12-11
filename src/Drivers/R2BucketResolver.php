<?php

namespace Vanishment\CustomDomains\Drivers;

use Vanishment\CustomDomains\Models\CustomDomain;

interface R2BucketResolver
{
    /** The R2 bucket this domain should serve. */
    public function bucketFor(CustomDomain $domain): string;
}
