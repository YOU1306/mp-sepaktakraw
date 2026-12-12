<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AadhaarVerificationSession extends Model
{
    public const STATUS_OTP_SENT = 'otp_sent';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'token_hash',
        'aadhaar_hash',
        'aadhaar_last_four',
        'provider',
        'provider_transaction_id',
        'status',
        'attempts',
        'consent_version',
        'consented_at',
        'consent_ip',
        'result_data',
        'verified_at',
        'consumed_at',
        'expires_at',
    ];

    protected $hidden = [
        'token_hash',
        'aadhaar_hash',
        'provider_transaction_id',
        'consent_ip',
        'result_data',
    ];

    protected function casts(): array
    {
        return [
            'provider_transaction_id' => 'encrypted',
            'result_data' => 'encrypted:array',
            'consented_at' => 'datetime',
            'verified_at' => 'datetime',
            'consumed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
