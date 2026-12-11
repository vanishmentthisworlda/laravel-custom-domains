<?php

namespace Vanishment\CustomDomains\Drivers;

/**
 * Marker for drivers that must only connect hostnames the user asked for. When such a
 * driver's owner adds a subdomain through the zone flow, the apex row created alongside
 * only carries the zone (`meta.zone_only`): it is never attached, so the owner's own
 * site on the apex is left alone. Without the marker the apex is attached as well.
 */
interface ServesRequestedHostsOnly {}
