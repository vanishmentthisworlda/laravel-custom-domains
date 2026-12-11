<?php

namespace Vanishment\CustomDomains\Support;

use Pdp\Domain;
use Pdp\Rules;
use Throwable;

/**
 * Hostname normalisation and registrable-domain (apex) detection via the Public Suffix List.
 */
class Hostname
{
    private static ?Rules $rules = null;

    private static ?string $rulesPath = null;

    public static function bundledListPath(): string
    {
        return dirname(__DIR__, 2).'/resources/psl/public_suffix_list.dat';
    }

    public static function refreshedListPath(): string
    {
        return storage_path('framework/cache/custom-domains-public-suffix-list.dat');
    }

    /** Returns a clean lowercase hostname, or null when the input is not a valid hostname. */
    public static function normalize(?string $input): ?string
    {
        $host = strtolower(trim((string) $input));
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);   // scheme
        $host = preg_replace('#[/?\#].*$#', '', $host);                 // path, query, fragment
        $host = preg_replace('#:\d+$#', '', $host);                     // port
        $host = preg_replace('#^\*\.#', '', $host);                     // wildcard
        $host = rtrim($host, '.');

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $host)) {
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: '';
        }

        if ($host === '' || strlen($host) > 253 || ! str_contains($host, '.')) {
            return null;
        }

        foreach (explode('.', $host) as $label) {
            if (! preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $label)) {
                return null;
            }
        }

        return $host;
    }

    /** The registrable domain (ICANN section), e.g. shop.example.co.uk -> example.co.uk. */
    public static function apex(string $host): ?string
    {
        try {
            $result = self::rules()->resolve(Domain::fromIDNA2008($host));

            if (! $result->suffix()->isICANN()) {
                // Fall back to the ICANN-only interpretation (ignore private suffixes such as github.io).
                $result = self::rules()->getICANNDomain(Domain::fromIDNA2008($host));
            }

            $registrable = $result->registrableDomain()->toString();

            return $registrable !== '' ? $registrable : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function isUnder(string $host, string $parent): bool
    {
        return $host === $parent || str_ends_with($host, '.'.$parent);
    }

    public static function rules(): Rules
    {
        $path = is_file(self::refreshedListPath()) ? self::refreshedListPath() : self::bundledListPath();

        if (self::$rules === null || self::$rulesPath !== $path) {
            self::$rules = Rules::fromPath($path);
            self::$rulesPath = $path;
        }

        return self::$rules;
    }

    public static function flushRules(): void
    {
        self::$rules = null;
        self::$rulesPath = null;
    }
}
