<?php

namespace App\Services\Aadhaar;

use App\Contracts\AadhaarAuthProvider;
use App\Exceptions\AadhaarAuthException;

class UnavailableAadhaarAuthProvider implements AadhaarAuthProvider
{
    public function sendOtp(string $aadhaarNumber, string $consentReference): array
    {
        throw new AadhaarAuthException('Aadhaar authentication provider is not configured.');
    }

    public function verifyOtp(string $transactionId, string $otp): array
    {
        throw new AadhaarAuthException('Aadhaar authentication provider is not configured.');
    }

    public function name(): string
    {
        return 'unavailable';
    }
}
