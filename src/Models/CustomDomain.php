<?php

namespace Vanishment\CustomDomains\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Vanishment\CustomDomains\Enums\DomainKind;
use Vanishment\CustomDomains\Enums\DomainMode;
use Vanishment\CustomDomains\Enums\DomainStatus;
use Vanishment\CustomDomains\Enums\Reason;
use Vanishment\CustomDomains\Resolver;

/**
 * @property string $id
 * @property string $hostname
 * @property string $apex
 * @property DomainKind $kind
 * @property DomainMode $mode
 * @property bool $via_operator
 * @property ?string $parent_id
 * @property string $driver
 * @property DomainStatus $status
 * @property ?Reason $status_reason
 * @property ?string $cloudflare_zone_id
 * @property ?array $nameservers
 * @property ?array $record_ids
 * @property ?array $scanned_records
 * @property ?array $meta
 * @property bool $replace_existing
 */
class CustomDomain extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $hidden = ['record_ids', 'meta'];

    protected function casts(): array
    {
        return [
            'kind' => DomainKind::class,
            'mode' => DomainMode::class,
            'status' => DomainStatus::class,
            'status_reason' => Reason::class,
            'via_operator' => 'boolean',
            'replace_existing' => 'boolean',
            'nameservers' => 'array',
            'record_ids' => 'array',
            'scanned_records' => 'array',
            'meta' => 'array',
            'nameservers_acknowledged_at' => 'datetime',
            'zone_requested_at' => 'datetime',
            'activated_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'delegation_lost_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return config('custom-domains.table', 'custom_domains');
    }

    protected static function booted(): void
    {
        $forget = fn (CustomDomain $domain) => app(Resolver::class)->forget($domain->hostname);

        static::saved($forget);
        static::deleted($forget);
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(static::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id');
    }

    public function scopeOwnedBy(Builder $query, Model $owner): void
    {
        $query->where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey());
    }

    public function isOwnedBy(?Model $owner): bool
    {
        return $owner !== null
            && $this->owner_type === $owner->getMorphClass()
            && (string) $this->owner_id === (string) $owner->getKey();
    }

    public function sameOwnerAs(CustomDomain $other): bool
    {
        return $this->owner_type === $other->owner_type && (string) $this->owner_id === (string) $other->owner_id;
    }

    public function ownsZone(): bool
    {
        return $this->mode === DomainMode::Zone;
    }

    /** Whether requests for this host should currently be served. */
    public function isServing(): bool
    {
        return match ($this->status) {
            DomainStatus::Active => true,
            DomainStatus::DelegationLost => $this->delegation_lost_at !== null
                && $this->delegation_lost_at->gt(now()->subHours((int) config('custom-domains.delegation_grace_hours', 72))),
            default => false,
        };
    }

    /** JSON-ready shape for the app's UI. */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'hostname' => $this->hostname,
            'apex' => $this->apex,
            'kind' => $this->kind->value,
            'mode' => $this->mode->value,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'reason' => $this->status_reason?->value,
            'message' => $this->status_reason?->message(),
            'nameservers' => $this->ownsZone() ? ($this->nameservers ?? []) : [],
            'serving' => $this->isServing(),
            'parent_id' => $this->parent_id,
            'activated_at' => $this->activated_at?->toIso8601String(),
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
        ];
    }
}
