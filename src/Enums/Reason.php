<?php

namespace Vanishment\CustomDomains\Enums;

enum Reason: string
{
    // Refusals (thrown before anything is created).
    case InvalidHostname = 'invalid_hostname';
    case NotRegistrable = 'not_registrable';
    case Unavailable = 'unavailable';          // neutral: taken, reserved, someone else's zone
    case AlreadyAdded = 'already_added';
    case RecordExists = 'record_exists';
    case ZoneNotActive = 'zone_not_active';
    case ApexFailed = 'apex_failed';
    case HasForeignSubdomains = 'has_foreign_subdomains';

    // Lifecycle reasons stored on the domain.
    case WaitingForApex = 'waiting_for_apex';
    case Attaching = 'attaching';
    case InAnotherAccount = 'in_another_account';
    case DelegationWindowExpired = 'delegation_window_expired';
    case DelegationLost = 'delegation_lost';
    case ZoneDeleted = 'zone_deleted';
    case RecordConflict = 'record_conflict';
    case ParentFailed = 'parent_failed';
    case DriverError = 'driver_error';
    case CloudflareError = 'cloudflare_error';

    public function message(): string
    {
        return match ($this) {
            self::InvalidHostname => 'That is not a valid domain name.',
            self::NotRegistrable => 'That is a public suffix, not a domain you can register.',
            self::Unavailable => 'This domain can\'t be added.',
            self::AlreadyAdded => 'You have already added this domain.',
            self::RecordExists => 'A DNS record with this name already exists in that zone.',
            self::ZoneNotActive => 'That zone exists but is not active yet.',
            self::ApexFailed => 'The main domain failed to connect. Retry or remove it first.',
            self::HasForeignSubdomains => 'This domain has subdomains that belong to someone else. They must be removed first.',
            self::WaitingForApex => 'Waiting for the main domain to connect.',
            self::Attaching => 'Connecting the domain to the app.',
            self::InAnotherAccount => 'This domain is already on another Cloudflare account. Remove it there first, then try again.',
            self::DelegationWindowExpired => 'The nameservers were not changed in time. Add the domain again to get fresh nameservers.',
            self::DelegationLost => 'The domain\'s nameservers no longer point to us.',
            self::ZoneDeleted => 'The domain\'s zone was removed.',
            self::RecordConflict => 'An existing DNS record uses this name. Confirm replacing it to continue.',
            self::ParentFailed => 'The main domain stopped working.',
            self::DriverError => 'The domain could not be connected to the app.',
            self::CloudflareError => 'Cloudflare returned an error. Try again later.',
        };
    }
}
