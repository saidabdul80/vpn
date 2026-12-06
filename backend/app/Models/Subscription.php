<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscription extends Model
{
    public const LIVE = ['trialing', 'active', 'past_due'];

    protected $fillable = ['access_code_id', 'plan_id', 'plan_price_id', 'buyer_email', 'status', 'current_period_start', 'current_period_end',
        'auto_renew', 'provider', 'card_summary'];

    protected $hidden = ['authorization', 'recovery_token_hash'];

    protected function casts(): array
    {
        return [
            'current_period_start' => 'datetime', 'current_period_end' => 'datetime', 'auto_renew' => 'boolean',
            'authorization' => 'encrypted:array', 'next_renewal_attempt_at' => 'datetime', 'recovery_expires_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function accessCode(): BelongsTo
    {
        return $this->belongsTo(AccessCode::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function canAutoRenew(): bool
    {
        return ! empty($this->authorization['authorization_code']);
    }
}
