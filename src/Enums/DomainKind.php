<?php

namespace Vanishment\CustomDomains\Enums;

enum DomainKind: string
{
    case Apex = 'apex';
    case Subdomain = 'subdomain';
}
