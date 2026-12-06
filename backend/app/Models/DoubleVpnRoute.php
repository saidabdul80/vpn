<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Double VPN pair: browser traffic enters at entry and leaves the internet at exit. */
class DoubleVpnRoute extends Model
{
    protected $fillable = ['entry_server_id', 'exit_server_id', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'entry_server_id');
    }

    public function exit(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'exit_server_id');
    }

    /** Routes customers can use now: active, both ends available, shared and running the proxy. */
    public function scopeUsable(Builder $q): Builder
    {
        $ok = fn ($s) => $s->available()->where('proxy_enabled', true)->where('dedicated', false);

        return $q->where('active', true)->whereHas('entry', $ok)->whereHas('exit', $ok);
    }

    /** Public id used by clients, e.g. "gb-lon-01~us-nyc-01". */
    public function publicId(): string
    {
        return $this->entry->hostname.'~'.$this->exit->hostname;
    }
}
