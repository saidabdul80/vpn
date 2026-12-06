<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Device extends Model
{
    use HasUlids;

    public const PLATFORMS = ['android', 'ios', 'windows', 'macos', 'linux', 'chrome'];

    protected $fillable = ['access_code_id', 'name', 'platform', 'app_version', 'wg_public_key', 'status'];

    /** ULIDs are generated for public_id only; the primary key stays an integer. */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function accessCode(): BelongsTo
    {
        return $this->belongsTo(AccessCode::class);
    }

    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }
}
