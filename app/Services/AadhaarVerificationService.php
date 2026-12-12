<?php

namespace App\Services;

use App\Contracts\AadhaarAuthProvider;
use App\Exceptions\AadhaarAuthException;
use App\Models\AadhaarVerificationSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AadhaarVerificationService
{
    public const CONSENT_VERSION = 'aadhaar-otp-v1';

    public const MAX_ATTEMPTS = 5;

    public function __construct(protected AadhaarAuthProvider $provider) {}

    /**
     * @return array{token: string, last_four: string, expires_at: string, test_otp?: string}
     */
    public function sendOtp(string $aadhaarNumber, ?string $ip): array
    {
        $aadhaarNumber = $this->digits($aadhaarNumber);
        if (! AadhaarNumberService::isValid($aadhaarNumber)) {
            throw new AadhaarAuthException('Enter a valid Aadhaar number.');
        }

        $consentReference = (string) Str::uuid();
        $response = $this->provider->sendOtp($aadhaarNumber, $consentReference);
        if (empty($response['transaction_id'])) {
            throw new AadhaarAuthException('The Aadhaar provider did not create a verification request.');
        }

        $token = Str::random(48);
        $expiresIn = min(600, max(60, (int) ($response['expires_in'] ?? 600)));
        $session = AadhaarVerificationSession::query()->create([
            'token_hash' => hash('sha256', $token),
            'aadhaar_hash' => $this->aadhaarHash($aadhaarNumber),
            'aadhaar_last_four' => substr($aadhaarNumber, -4),
            'provider' => $this->provider->name(),
            'provider_transaction_id' => $response['transaction_id'],
            'status' => AadhaarVerificationSession::STATUS_OTP_SENT,
            'consent_version' => self::CONSENT_VERSION,
            'consented_at' => now(),
            'consent_ip' => $ip,
            'expires_at' => now()->addSeconds($expiresIn),
        ]);

        AuditService::logModel('aadhaar_otp_requested', $session, [
            'provider' => $session->provider,
            'last_four' => $session->aadhaar_last_four,
            'consent_version' => self::CONSENT_VERSION,
        ]);

        $result = [
            'token' => $token,
            'last_four' => $session->aadhaar_last_four,
            'expires_at' => $session->expires_at->toIso8601String(),
        ];

        if (app()->environment(['local', 'testing']) && isset($response['test_otp'])) {
            $result['test_otp'] = $response['test_otp'];
        }

        return $result;
    }

    public function verifyOtp(string $token, string $otp): bool
    {
        $session = AadhaarVerificationSession::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if (! $session
            || $session->expires_at->isPast()
            || $session->consumed_at
            || $session->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }

        $response = $this->provider->verifyOtp($session->provider_transaction_id, $otp);

        return DB::transaction(function () use ($session, $response): bool {
            $locked = AadhaarVerificationSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->verified_at) {
                return true;
            }

            if (! ($response['verified'] ?? false)) {
                $locked->increment('attempts');
                if ($locked->attempts >= self::MAX_ATTEMPTS) {
                    $locked->update(['status' => AadhaarVerificationSession::STATUS_FAILED]);
                }

                return false;
            }

            $result = array_filter([
                'reference_id' => $response['reference_id'] ?? null,
                'name' => $response['name'] ?? null,
                'dob' => $response['dob'] ?? null,
            ], fn ($value) => $value !== null && $value !== '');

            $locked->update([
                'status' => AadhaarVerificationSession::STATUS_VERIFIED,
                'result_data' => $result,
                'verified_at' => now(),
            ]);
            AuditService::logModel('aadhaar_otp_verified', $locked, [
                'provider' => $locked->provider,
                'last_four' => $locked->aadhaar_last_four,
            ]);

            return true;
        });
    }

    public function isVerifiedFor(?string $token, string $aadhaarNumber): bool
    {
        if (! $token) {
            return false;
        }

        return AadhaarVerificationSession::query()
            ->where('token_hash', hash('sha256', $token))
            ->where('aadhaar_hash', $this->aadhaarHash($aadhaarNumber))
            ->where('status', AadhaarVerificationSession::STATUS_VERIFIED)
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>=', now())
            ->exists();
    }

    public function consumeVerifiedFor(?string $token, string $aadhaarNumber): ?AadhaarVerificationSession
    {
        if (! $token) {
            return null;
        }

        return DB::transaction(function () use ($token, $aadhaarNumber) {
            $session = AadhaarVerificationSession::query()
                ->where('token_hash', hash('sha256', $token))
                ->where('aadhaar_hash', $this->aadhaarHash($aadhaarNumber))
                ->where('status', AadhaarVerificationSession::STATUS_VERIFIED)
                ->whereNotNull('verified_at')
                ->whereNull('consumed_at')
                ->where('expires_at', '>=', now())
                ->lockForUpdate()
                ->first();

            if (! $session) {
                return null;
            }

            $session->update(['consumed_at' => now()]);

            return $session;
        });
    }

    public function aadhaarHash(string $aadhaarNumber): string
    {
        return hash_hmac('sha256', $this->digits($aadhaarNumber), (string) config('app.key'));
    }

    protected function digits(string $value): string
    {
        return preg_replace('/\D/', '', $value) ?? '';
    }
}
