<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DeviceLinkToken extends Model
{
    public const TTL_MINUTES = 5;

    protected $fillable = ['access_code_id', 'token_hash', 'expires_at', 'used_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /** Create a token for a code; returns the plain value (shown once). */
    public static function issue(AccessCode $code): string
    {
        $plain = 'ashl_'.Str::random(40);
        self::create(['access_code_id' => $code->id, 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addMinutes(self::TTL_MINUTES)]);

        return $plain;
    }
}
