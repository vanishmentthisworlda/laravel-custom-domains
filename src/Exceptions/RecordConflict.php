<?php

namespace Vanishment\CustomDomains\Exceptions;

use RuntimeException;

/** A same-name A/AAAA/CNAME record exists and the tenant has not confirmed replacing it. */
class RecordConflict extends RuntimeException {}
