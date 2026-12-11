<?php

namespace Vanishment\CustomDomains\Cloudflare;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin Cloudflare v4 client. The only class in the package that speaks HTTP.
 */
class Client
{
    public const CODE_ZONE_ALREADY_EXISTS = 1061;

    public function __construct(
        protected ?string $token,
        protected ?string $accountId,
        protected string $baseUrl = 'https://api.cloudflare.com/client/v4/',
        protected int $timeout = 20,
    ) {}

    public function configured(): bool
    {
        return filled($this->token) && filled($this->accountId);
    }

    public function accountId(): ?string
    {
        return $this->accountId;
    }

    // ---- Zones ------------------------------------------------------------

    /** Find a zone by exact name in our account, any status. */
    public function findZone(string $name): ?array
    {
        $zones = $this->get('zones', ['name' => $name, 'account.id' => $this->accountId, 'per_page' => 5]);

        return collect($zones)->firstWhere('name', $name);
    }

    public function createZone(string $name): array
    {
        return $this->send('post', 'zones', [
            'name' => $name,
            'account' => ['id' => $this->accountId],
            'type' => 'full',
        ]);
    }

    public function getZone(string $zoneId): array
    {
        return $this->get("zones/{$zoneId}");
    }

    public function deleteZone(string $zoneId): void
    {
        $this->sendIgnoringNotFound('delete', "zones/{$zoneId}");
    }

    public function requestActivationCheck(string $zoneId): void
    {
        $this->send('put', "zones/{$zoneId}/activation_check");
    }

    public function setSslMode(string $zoneId, string $mode): void
    {
        $this->send('patch', "zones/{$zoneId}/settings/ssl", ['value' => $mode]);
    }

    /** @return array{count: int, plans: array<string, int>} */
    public function zoneSummary(): array
    {
        $response = $this->request()->get('zones', ['account.id' => $this->accountId, 'per_page' => 50]);
        $body = $this->unwrap($response);

        return [
            'count' => (int) ($response->json('result_info.total_count') ?? count($body)),
            'plans' => collect($body)->countBy(fn ($zone) => $zone['plan']['name'] ?? 'unknown')->all(),
        ];
    }

    // ---- DNS records --------------------------------------------------------

    public function recordsNamed(string $zoneId, string $name): array
    {
        return $this->get("zones/{$zoneId}/dns_records", ['name' => $name, 'per_page' => 100]);
    }

    public function createRecord(string $zoneId, array $record): array
    {
        return $this->send('post', "zones/{$zoneId}/dns_records", $record);
    }

    public function deleteRecord(string $zoneId, string $recordId): void
    {
        $this->sendIgnoringNotFound('delete', "zones/{$zoneId}/dns_records/{$recordId}");
    }

    public function triggerDnsScan(string $zoneId): void
    {
        $this->send('post', "zones/{$zoneId}/dns_records/scan/trigger");
    }

    public function scannedRecords(string $zoneId): array
    {
        return $this->get("zones/{$zoneId}/dns_records/scan/review");
    }

    public function reviewScannedRecords(string $zoneId, array $accepts, array $rejects): array
    {
        return $this->send('post', "zones/{$zoneId}/dns_records/scan/review", [
            'accepts' => array_values($accepts),
            'rejects' => array_values(array_map(fn ($id) => ['id' => $id], $rejects)),
        ]);
    }

    // ---- R2 custom domains ----------------------------------------------------

    public function attachR2Domain(string $bucket, string $domain, string $zoneId): array
    {
        return $this->send('post', "accounts/{$this->accountId}/r2/buckets/{$bucket}/domains/custom", [
            'domain' => $domain,
            'zoneId' => $zoneId,
            'enabled' => true,
        ]);
    }

    public function r2Domain(string $bucket, string $domain): array
    {
        return $this->get("accounts/{$this->accountId}/r2/buckets/{$bucket}/domains/custom/{$domain}");
    }

    public function detachR2Domain(string $bucket, string $domain): void
    {
        $this->sendIgnoringNotFound('delete', "accounts/{$this->accountId}/r2/buckets/{$bucket}/domains/custom/{$domain}");
    }

    // ---- Account / token ------------------------------------------------------

    public function verifyToken(): array
    {
        try {
            return $this->get('user/tokens/verify');
        } catch (CloudflareException) {
            return $this->get("accounts/{$this->accountId}/tokens/verify");
        }
    }

    public function account(): array
    {
        return $this->get("accounts/{$this->accountId}");
    }

    // ---- Plumbing -------------------------------------------------------------

    public function get(string $path, array $query = []): array
    {
        return $this->unwrap($this->call(fn () => $this->request()->get($path, $query)));
    }

    public function send(string $method, string $path, array $body = []): array
    {
        return $this->unwrap($this->call(fn () => $body === []
            ? $this->request()->{$method}($path)
            : $this->request()->{$method}($path, $body)));
    }

    protected function sendIgnoringNotFound(string $method, string $path): void
    {
        try {
            $this->send($method, $path);
        } catch (CloudflareException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }
        }
    }

    protected function call(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw new CloudflareException('Cloudflare unreachable: '.$e->getMessage());
        }
    }

    protected function request(): PendingRequest
    {
        if (! $this->configured()) {
            throw new CloudflareException('Cloudflare is not configured (token and account id are required).');
        }

        return Http::baseUrl($this->baseUrl)
            ->withToken($this->token)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout);
    }

    protected function unwrap(Response $response): array
    {
        $json = $response->json();

        if (! is_array($json) || ! ($json['success'] ?? false) || $response->failed()) {
            $errors = is_array($json) ? ($json['errors'] ?? []) : [];
            $message = $errors[0]['message'] ?? ('Cloudflare request failed with HTTP '.$response->status());

            throw new CloudflareException($message, $response->status(), $errors);
        }

        return is_array($json['result'] ?? null) ? $json['result'] : [];
    }
}
