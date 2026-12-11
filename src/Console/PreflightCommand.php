<?php

namespace Vanishment\CustomDomains\Console;

use Illuminate\Console\Command;
use Throwable;
use Vanishment\CustomDomains\Cloudflare\Client;

/**
 * Deploy-time check: config, token, account access, zone count/plans, and
 * (optionally, with a side effect in a test zone) DNS write permission.
 */
class PreflightCommand extends Command
{
    protected $signature = 'custom-domains:preflight
        {--write-test= : Zone name to prove DNS:Edit by creating and deleting a TXT record}';

    protected $description = 'Verify Cloudflare credentials and custom-domain configuration.';

    private bool $ok = true;

    public function handle(Client $cloudflare): int
    {
        $this->line('<options=bold>Configuration</>');
        $this->assert(filled(config('custom-domains.cloudflare.token')), 'API token is set');
        $this->assert(filled(config('custom-domains.cloudflare.account_id')), 'Account ID is set');

        $driver = (string) config('custom-domains.driver', 'origin');
        if ($driver === 'origin') {
            $o = (array) config('custom-domains.drivers.origin', []);
            $this->assert(filled($o['ipv4'] ?? null) || filled($o['ipv6'] ?? null) || filled($o['cname'] ?? null), 'Origin target (ipv4/ipv6/cname) is set');
        }
        $this->assert(in_array(config('custom-domains.ssl_mode'), ['off', 'flexible', 'full', 'strict'], true), 'SSL mode is valid ('.config('custom-domains.ssl_mode').')');

        if (! $cloudflare->configured()) {
            return $this->finish();
        }

        $this->newLine();
        $this->line('<options=bold>Cloudflare</>');

        $this->attempt('Token is active', function () use ($cloudflare) {
            $token = $cloudflare->verifyToken();

            return ($token['status'] ?? null) === 'active' ? null : 'status: '.($token['status'] ?? 'unknown');
        });

        $this->attempt('Account is reachable', fn () => ($cloudflare->account()['name'] ?? null) ? null : 'no account name returned');

        $this->attempt('Zones can be listed (Zone:Read)', function () use ($cloudflare) {
            $summary = $cloudflare->zoneSummary();
            $plans = collect($summary['plans'])->map(fn ($n, $plan) => "{$plan}: {$n}")->implode(', ');
            $this->line("    zones in account: {$summary['count']}".($plans ? " (first page: {$plans})" : ''));

            return null;
        });

        if ($zone = $this->option('write-test')) {
            $this->attempt("DNS write works in {$zone} (DNS:Edit)", function () use ($cloudflare, $zone) {
                $found = $cloudflare->findZone($zone) ?? throw new \RuntimeException('zone not found in account');
                $record = $cloudflare->createRecord($found['id'], [
                    'type' => 'TXT', 'name' => '_custom-domains-preflight.'.$zone, 'content' => 'preflight '.now()->toIso8601String(), 'ttl' => 60,
                ]);
                $cloudflare->deleteRecord($found['id'], $record['id']);

                return null;
            });
        } else {
            $this->warn('  - Zone create, DNS edit and SSL settings permissions are not verified without side effects.');
            $this->warn('    Run with --write-test=<a zone you own> to prove DNS:Edit.');
        }

        return $this->finish();
    }

    private function attempt(string $label, callable $check): void
    {
        try {
            $problem = $check();
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }

        $this->assert($problem === null, $label.($problem ? " — {$problem}" : ''));
    }

    private function assert(bool $passed, string $label): void
    {
        $this->ok = $this->ok && $passed;
        $passed ? $this->line("  <info>✓</info> {$label}") : $this->line("  <error>✗</error> {$label}");
    }

    private function finish(): int
    {
        $this->newLine();
        $this->ok ? $this->info('Preflight passed.') : $this->error('Preflight failed.');

        return $this->ok ? self::SUCCESS : self::FAILURE;
    }
}
