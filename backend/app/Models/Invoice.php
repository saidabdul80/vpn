<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends Model
{
    protected $fillable = ['payment_id', 'subscription_id', 'number', 'issued_at', 'buyer_email', 'currency', 'amount_minor', 'lines'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'lines' => 'array', 'amount_minor' => 'integer'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
