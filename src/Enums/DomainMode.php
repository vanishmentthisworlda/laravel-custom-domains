<?php

namespace Vanishment\CustomDomains\Enums;

enum DomainMode: string
{
    /** We own a whole zone for this apex (customer moved nameservers to us). */
    case Zone = 'zone';

    /** Only DNS record(s) in a zone that is owned elsewhere (tenant's apex row or an operator zone). */
    case Record = 'record';
}
