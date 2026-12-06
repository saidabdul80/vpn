<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Server extends Model
{
    public const STATUSES = ['provisioning', 'verifying', 'active', 'degraded', 'maintenance', 'disabled', 'decommissioned'];

    protected $fillable = ['hostname', 'city_id', 'provider', 'provider_region', 'provider_zone', 'bundle_id', 'ipv4', 'status', 'wg_port',
        'wg_address', 'proxy_port', 'proxy_enabled', 'capacity_peers', 'features', 'dedicated'];

    protected $hidden = ['agent_cert_fingerprint'];

    protected function casts(): array
    {
        return [
            'features' => 'array',
            'last_health' => 'array',
            'proxy_enabled' => 'boolean',
            'dedicated' => 'boolean',
            'dedicated_assigned_at' => 'datetime',
            'dedicated_released_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'agent_cert_expires_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    /** Servers customers may see and connect to: active, verified, and heard from recently. */
    public function scopeAvailable(Builder $q): Builder
    {
        return $q->where('status', 'active')
            ->whereNotNull('verified_at')
            ->whereNotNull('wg_public_key')
            ->where('last_heartbeat_at', '>=', now()->subSeconds(config('ashlab.agent.heartbeat_stale_seconds')));
    }

    /** Shared servers, plus dedicated ones assigned to this code. */
    public function scopeVisibleTo(Builder $q, AccessCode $code): Builder
    {
        return $q->where(fn ($w) => $w->where('dedicated', false)->orWhere('dedicated_access_code_id', $code->id));
    }

    public function dedicatedTo(): BelongsTo
    {
        return $this->belongsTo(AccessCode::class, 'dedicated_access_code_id');
    }

    public function fqdn(): string
    {
        return $this->hostname.'.'.config('ashlab.vpn_domain');
    }

    public function loadRatio(): float
    {
        return $this->capacity_peers > 0 ? min(1.0, $this->peers_active / $this->capacity_peers) : 1.0;
    }
}
