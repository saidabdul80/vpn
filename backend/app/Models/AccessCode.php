<?php

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    protected $fillable = ['label', 'code_hash', 'code_hint', 'device_limit', 'features', 'status', 'source',
        'is_complimentary', 'expires_at', 'created_by'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'features' => 'array',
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
}
