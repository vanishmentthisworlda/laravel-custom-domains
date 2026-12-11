<?php

namespace Vanishment\CustomDomains\Drivers;

enum DriverStatus: string
{
    case Live = 'live';
    case Pending = 'pending';
    case Error = 'error';
}
