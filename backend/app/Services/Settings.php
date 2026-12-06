<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/** Dashboard-editable settings (not secrets: those stay in .env). Cached per request and in the cache store. */
class Settings
{
    private array $memo = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = Cache::rememberForever('ashlab:setting:'.$key, fn () => ['v' => Setting::find($key)?->value]);
        }

        return $this->memo[$key]['v'] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('ashlab:setting:'.$key);
        unset($this->memo[$key]);
    }
}
