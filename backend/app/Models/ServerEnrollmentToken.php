<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServerEnrollmentToken extends Model
{
    protected $fillable = ['server_id', 'token_hash', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
