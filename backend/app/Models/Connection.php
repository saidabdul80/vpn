<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Connection extends Model
{
    protected $fillable = ['device_id', 'server_id', 'protocol', 'tunnel_ipv4', 'status', 'active_ip_key'];

    protected function casts(): array
    {
        return ['last_handshake_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
