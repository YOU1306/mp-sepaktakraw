<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAttempt extends Model
{
    protected $fillable = [
        'payment_id',
        'gateway_payment_id',
        'status',
        'amount',
        'currency',
        'method',
        'error_code',
        'error_reason',
        'error_description',
        'attempted_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'attempted_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
