<?php

namespace Vanishment\CustomDomains\Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * In-memory Cloudflare v4 API behind Http::fake(). Tests mutate zone status
 * (e.g. activate()) to simulate the customer changing nameservers.
 */
class FakeCloudflare
{
    /** @var array<string, array> id => zone */
    public array $zones = [];

    /** @var array<string, array<string, array>> zoneId => (recordId => record) */
    public array $records = [];

    /** @var array<string, array> zoneId => scanned records */
    public array $scan = [];

    /** @var array<string, array> "bucket|domain" => r2 custom domain */
    public array $r2 = [];

    public array $calls = [];

    /** Names whose zone creation should fail as "exists on another account". */
    public array $foreignZones = [];

    public bool $down = false;

    public static function install(): self
    {
        $fake = new self;
        Http::fake(fn (Request $request) => $fake->handle($request));

        return $fake;
    }

    public function addZone(string $name, string $status = 'active', ?string $createdOn = null): array
    {
        $id = Str::lower(Str::random(32));

        return $this->zones[$id] = [
            'id' => $id, 'name' => $name, 'status' => $status,
            'name_servers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'],
            'created_on' => $createdOn ?? now()->toIso8601String(),
            'plan' => ['name' => 'Free Website'],
        ];
    }

    public function zoneNamed(string $name): ?array
    {
        return collect($this->zones)->firstWhere('name', $name);
    }

    public function setZoneStatus(string $name, string $status): void
    {
        $zone = $this->zoneNamed($name);
        $this->zones[$zone['id']]['status'] = $status;
    }

    public function addRecord(string $zoneName, string $type, string $name, string $content = '192.0.2.1'): array
    {
        $zoneId = $this->zoneNamed($zoneName)['id'];
        $id = Str::lower(Str::random(32));

        return $this->records[$zoneId][$id] = compact('id', 'type', 'name', 'content');
    }

    public function recordsIn(string $zoneName): array
    {
        $zone = $this->zoneNamed($zoneName);

        return $zone ? array_values($this->records[$zone['id']] ?? []) : [];
    }

    public function called(string $method, string $pathPattern): int
    {
        return collect($this->calls)->filter(fn ($c) => $c[0] === $method && preg_match($pathPattern, $c[1]))->count();
    }

    public function handle(Request $request)
    {
        $method = strtoupper($request->method());
        $url = parse_url($request->url());
        $path = Str::after($url['path'], '/client/v4/');
        parse_str($url['query'] ?? '', $query);
        $body = $request->data();
        $this->calls[] = [$method, $path];

        if ($this->down) {
            return Http::response(['success' => false, 'errors' => [['code' => 10000, 'message' => 'down']]], 500);
        }

        return match (true) {
            $method === 'GET' && $path === 'zones' => $this->ok(array_values(array_filter($this->zones,
                fn ($z) => ! isset($query['name']) || $z['name'] === $query['name'])), ['total_count' => count($this->zones)]),
            $method === 'POST' && $path === 'zones' => $this->createZone($body['name']),
            $method === 'GET' && preg_match('#^zones/(\w+)$#', $path, $m) === 1 => isset($this->zones[$m[1]]) ? $this->ok($this->zones[$m[1]]) : $this->notFound(),
            $method === 'DELETE' && preg_match('#^zones/(\w+)$#', $path, $m) === 1 => $this->deleteZone($m[1]),
            $method === 'PUT' && preg_match('#^zones/\w+/activation_check$#', $path) === 1 => $this->ok(['id' => 'x']),
            $method === 'PATCH' && preg_match('#^zones/\w+/settings/ssl$#', $path) === 1 => $this->ok(['id' => 'ssl', 'value' => $body['value']]),
            $method === 'POST' && preg_match('#^zones/\w+/dns_records/scan/trigger$#', $path) === 1 => $this->ok([]),
            $method === 'GET' && preg_match('#^zones/(\w+)/dns_records/scan/review$#', $path, $m) === 1 => $this->ok($this->scan[$m[1]] ?? []),
            $method === 'POST' && preg_match('#^zones/(\w+)/dns_records/scan/review$#', $path, $m) === 1 => $this->review($m[1], $body),
            $method === 'GET' && preg_match('#^zones/(\w+)/dns_records$#', $path, $m) === 1 => $this->ok(array_values(array_filter($this->records[$m[1]] ?? [],
                fn ($r) => ! isset($query['name']) || $r['name'] === $query['name']))),
            $method === 'POST' && preg_match('#^zones/(\w+)/dns_records$#', $path, $m) === 1 => $this->createRecord($m[1], $body),
            $method === 'DELETE' && preg_match('#^zones/(\w+)/dns_records/(\w+)$#', $path, $m) === 1 => $this->deleteRecord($m[1], $m[2]),
            $method === 'POST' && preg_match('#^accounts/\w+/r2/buckets/([\w-]+)/domains/custom$#', $path, $m) === 1 => $this->attachR2($m[1], $body),
            $method === 'GET' && preg_match('#^accounts/\w+/r2/buckets/([\w-]+)/domains/custom/(.+)$#', $path, $m) === 1 => isset($this->r2["{$m[1]}|{$m[2]}"]) ? $this->ok($this->r2["{$m[1]}|{$m[2]}"]) : $this->notFound(),
            $method === 'DELETE' && preg_match('#^accounts/\w+/r2/buckets/([\w-]+)/domains/custom/(.+)$#', $path, $m) === 1 => $this->detachR2($m[1], $m[2]),
            $method === 'GET' && $path === 'user/tokens/verify' => $this->ok(['id' => 't', 'status' => 'active']),
            $method === 'GET' && preg_match('#^accounts/\w+$#', $path) === 1 => $this->ok(['id' => 'acct', 'name' => 'Test account']),
            default => Http::response(['success' => false, 'errors' => [['code' => 7000, 'message' => "No route for {$method} {$path}"]]], 400),
        };
    }

    public function r2Status(string $bucket, string $domain, string $ownership, string $ssl): void
    {
        $this->r2["{$bucket}|{$domain}"]['status'] = compact('ownership', 'ssl');
    }

    private function createZone(string $name)
    {
        if (in_array($name, $this->foreignZones, true)) {
            return Http::response(['success' => false, 'errors' => [['code' => 1061, 'message' => "{$name} already exists"]]], 400);
        }

        return $this->ok($this->addZone($name, 'pending'));
    }

    private function deleteZone(string $id)
    {
        if (! isset($this->zones[$id])) {
            return $this->notFound();
        }
        unset($this->zones[$id], $this->records[$id]);

        return $this->ok(['id' => $id]);
    }

    private function createRecord(string $zoneId, array $body)
    {
        $id = Str::lower(Str::random(32));

        return $this->ok($this->records[$zoneId][$id] = ['id' => $id] + $body);
    }

    private function deleteRecord(string $zoneId, string $id)
    {
        if (! isset($this->records[$zoneId][$id])) {
            return $this->notFound();
        }
        unset($this->records[$zoneId][$id]);

        return $this->ok(['id' => $id]);
    }

    private function review(string $zoneId, array $body)
    {
        foreach ($body['accepts'] ?? [] as $record) {
            $this->records[$zoneId][$record['id']] = $record;
        }

        return $this->ok(['accepts' => $body['accepts'] ?? [], 'rejects' => $body['rejects'] ?? []]);
    }

    private function attachR2(string $bucket, array $body)
    {
        return $this->ok($this->r2["{$bucket}|{$body['domain']}"] = [
            'domain' => $body['domain'], 'zoneId' => $body['zoneId'], 'enabled' => true,
            'status' => ['ownership' => 'pending', 'ssl' => 'initializing'],
        ]);
    }

    private function detachR2(string $bucket, string $domain)
    {
        unset($this->r2["{$bucket}|{$domain}"]);

        return $this->ok(['domain' => $domain]);
    }

    private function ok(array $result, array $info = [])
    {
        return Http::response(['success' => true, 'errors' => [], 'result' => $result, 'result_info' => $info]);
    }

    private function notFound()
    {
        return Http::response(['success' => false, 'errors' => [['code' => 1001, 'message' => 'not found']]], 404);
    }
}
