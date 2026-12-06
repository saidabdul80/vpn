<?php

namespace App\Support;

/** Feature flags an access code (or, from Phase 8, its plan) can carry. */
final class Features
{
    public const THREAT_PROTECTION = 'threat_protection';

    public const DOUBLE_VPN = 'double_vpn';

    /** Feature → label shown in the dashboard. Dedicated IP is granted by assigning a server, not a flag. */
    public const ALL = [
        self::THREAT_PROTECTION => 'Threat Protection',
        self::DOUBLE_VPN => 'Double VPN',
    ];

    /** Threat Protection category → label. Must match blocklists.category. */
    public const THREAT_CATEGORIES = [
        'malware' => 'Malware, phishing & scams',
        'ads' => 'Ads & trackers',
    ];

    /** @return list<string> */
    public static function defaults(): array
    {
        return array_values(array_intersect(config('ashlab.features.default', []), array_keys(self::ALL)));
    }

    /** @param  mixed  $value  @return list<string> */
    public static function clean(mixed $value): array
    {
        return array_values(array_unique(array_intersect(is_array($value) ? $value : [], array_keys(self::ALL))));
    }
}
