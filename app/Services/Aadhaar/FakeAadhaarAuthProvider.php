<?php

namespace App\Services\Aadhaar;

use App\Contracts\AadhaarAuthProvider;
use Illuminate\Support\Str;

class FakeAadhaarAuthProvider implements AadhaarAuthProvider
{
    public const OTP = '123456';

    public function sendOtp(string $aadhaarNumber, string $consentReference): array
    {
        return [
            'transaction_id' => 'fake_'.Str::uuid(),
            'expires_in' => 600,
            'test_otp' => self::OTP,
        ];
    }

    public function verifyOtp(string $transactionId, string $otp): array
    {
        return [
            'verified' => hash_equals(self::OTP, $otp),
            'reference_id' => 'FAKE-'.Str::upper(Str::random(12)),
        ];
    }

    public function name(): string
    {
        return 'fake';
    }
}
