<?php

namespace App\Models;

use App\Support\Features;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $fillable = ['code', 'name', 'description', 'duration_days', 'device_limit', 'features', 'trial_days', 'is_public', 'sort_order', 'active'];

    protected function casts(): array
    {
        return ['features' => 'array', 'is_public' => 'boolean', 'active' => 'boolean'];
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class);
    }

    /** @return list<string> */
    public function featureList(): array
    {
        return Features::clean($this->features);
    }
}
