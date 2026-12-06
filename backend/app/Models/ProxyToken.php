<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProxyToken extends Model
{
    protected $fillable = ['jti', 'device_id', 'server_id', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
