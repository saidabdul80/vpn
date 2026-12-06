<?php

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use App\Support\Features;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Sanctum\HasApiTokens;

/** The authenticated principal of the user API (no password: holders prove possession of the code). */
class AccessCode extends Model implements AuthenticatableContract
{
    use Authenticatable, HasApiTokens;

    /** Access codes have no remember-me token. */
    public function getRememberTokenName()
    {
        return '';
    }

    protected $fillable = ['label', 'code_hash', 'code_hint', 'device_limit', 'features', 'plan_id', 'settings', 'status', 'source',
        'is_complimentary', 'expires_at', 'created_by'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'features' => 'array',
            'settings' => 'array',
            'is_complimentary' => 'boolean',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function isUsable(): bool
    {
        return $this->status === 'active' && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function activeDeviceCount(): int
    {
        return $this->devices()->where('status', 'active')->count();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function dedicatedServers(): HasMany
    {
        return $this->hasMany(Server::class, 'dedicated_access_code_id');
    }

    /** Features in effect: the code's own list, else its plan's, else the defaults. @return list<string> */
    public function effectiveFeatures(): array
    {
        if ($this->features !== null) {
            return Features::clean($this->features);
        }
        if ($this->plan_id && $this->plan) {
            return Features::clean($this->plan->features);
        }

        return Features::defaults();
    }

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->effectiveFeatures(), true);
    }

    /** Threat Protection categories the user chose (or the defaults), ignoring the feature flag. @return list<string> */
    public function chosenThreatCategories(): array
    {
        $chosen = $this->settings['threat_protection'] ?? config('ashlab.threat_protection.default_categories', []);

        return array_values(array_intersect(array_keys(Features::THREAT_CATEGORIES), (array) $chosen));
    }

    /** Categories to enforce in proxy tokens: empty when the feature is off. @return list<string> */
    public function threatProtection(): array
    {
        return $this->hasFeature(Features::THREAT_PROTECTION) ? $this->chosenThreatCategories() : [];
    }
}
