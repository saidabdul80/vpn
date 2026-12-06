<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One Threat Protection source list. Lists of the same category are merged for the nodes. */
class Blocklist extends Model
{
    protected $fillable = ['category', 'name', 'source_url', 'format', 'licence', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'fetched_at' => 'datetime'];
    }
}
