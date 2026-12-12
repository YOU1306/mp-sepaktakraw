<?php

namespace App\Contracts;

interface AadhaarAuthProvider
{
    /**
     * @return array{transaction_id: string, expires_in: int, test_otp?: string}
     */
    public function sendOtp(string $aadhaarNumber, string $consentReference): array;

    /**
     * @return array{verified: bool, reference_id?: string, name?: string, dob?: string}
     */
    public function verifyOtp(string $transactionId, string $otp): array;

    public function name(): string;
}
