<?php

namespace App\Services;

use App\Models\AdminUser;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

class Audit
{
    public static function log(?AdminUser $admin, string $action, ?Model $subject = null, array $meta = []): void
    {
        $ip = request()?->ip();
        AuditLog::create([
            'admin_user_id' => $admin?->id,
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'ip_hash' => $ip ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
            'metadata' => $meta ?: null,
        ]);
    }
}
