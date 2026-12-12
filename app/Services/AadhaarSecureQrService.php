<?php

namespace App\Services;

use App\Models\AadhaarVerificationSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Shakil\AadhaarOffline\Data\OfflineKyc;
use Shakil\AadhaarOffline\Exceptions\AadhaarOfflineException;
use Shakil\AadhaarOffline\OfflineKycReader;
use Throwable;

class AadhaarSecureQrService
{
    public const CONSENT_VERSION = 'aadhaar-secure-qr-v1';

    public const PROVIDER = 'uidai_secure_qr';

    public const TOKEN_LIFETIME_MINUTES = 20;

    /**
     * Verify a signed Secure QR and create a short-lived, single-use registration token.
     *
     * @return array{token: string, masked_aadhaar: string, generated_at: string, expires_at: string}
     *
     * @throws AadhaarOfflineException
     */
    public function verify(
        string $payload,
        string $name,
        string $dob,
        ?string $mobile,
        ?string $ip,
    ): array {
        $kyc = $this->reader()->verifySecureQr($payload);

        $nameMatch = $this->namesMatch($kyc->name(), $name);
        $dobMatch = $this->dateOfBirthMatches($kyc, $dob);
        $mobileMatch = $this->mobileMatches($kyc, $mobile);

        if (! $nameMatch || ! $dobMatch) {
            throw new AadhaarOfflineException(
                'The name or date of birth in the Secure QR does not match the application.',
            );
        }

        if ($mobileMatch === false) {
            throw new AadhaarOfflineException(
                'The mobile number in the Secure QR does not match the application contact number.',
            );
        }

        $token = Str::random(64);
        $expiresAt = now()->addMinutes(self::TOKEN_LIFETIME_MINUTES);
        $referenceId = $kyc->referenceId();

        $session = AadhaarVerificationSession::query()->create([
            'token_hash' => hash('sha256', $token),
            'aadhaar_hash' => $this->referenceHash($referenceId),
            'aadhaar_last_four' => $kyc->lastFourDigits(),
            'provider' => self::PROVIDER,
            'provider_transaction_id' => $referenceId,
            'status' => AadhaarVerificationSession::STATUS_VERIFIED,
            'attempts' => 0,
            'consent_version' => self::CONSENT_VERSION,
            'consented_at' => now(),
            'consent_ip' => $ip,
            'result_data' => [
                'source' => 'secure_qr',
                'generated_at' => $kyc->generatedAt()->format(DATE_ATOM),
                'name_match' => true,
                'dob_match' => true,
                'mobile_match' => $mobileMatch,
                'identity_hash' => $this->identityHash($name, $dob, $mobile),
            ],
            'verified_at' => now(),
            'expires_at' => $expiresAt,
        ]);

        AuditService::logModel('aadhaar_secure_qr_verified', $session, [
            'provider' => self::PROVIDER,
            'last_four' => $session->aadhaar_last_four,
            'consent_version' => self::CONSENT_VERSION,
        ]);

        return [
            'token' => $token,
            'masked_aadhaar' => $kyc->maskedAadhaar(),
            'generated_at' => $kyc->generatedAt()->format(DATE_ATOM),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function isVerifiedFor(?string $token, string $name, string $dob, ?string $mobile = null): bool
    {
        $session = $this->validSession($token);

        return $session !== null
            && ($session->result_data['name_match'] ?? false) === true
            && ($session->result_data['dob_match'] ?? false) === true
            && hash_equals(
                (string) ($session->result_data['identity_hash'] ?? ''),
                $this->identityHash($name, $dob, $mobile),
            );
    }

    public function consumeVerifiedFor(
        ?string $token,
        string $name,
        string $dob,
        ?string $mobile = null,
    ): ?AadhaarVerificationSession {
        if (! $token) {
            return null;
        }

        return DB::transaction(function () use ($token, $name, $dob, $mobile) {
            $session = AadhaarVerificationSession::query()
                ->where('token_hash', hash('sha256', $token))
                ->where('provider', self::PROVIDER)
                ->where('status', AadhaarVerificationSession::STATUS_VERIFIED)
                ->whereNotNull('verified_at')
                ->whereNull('consumed_at')
                ->where('expires_at', '>=', now())
                ->lockForUpdate()
                ->first();

            if (! $session
                || ($session->result_data['name_match'] ?? false) !== true
                || ($session->result_data['dob_match'] ?? false) !== true
                || ! hash_equals(
                    (string) ($session->result_data['identity_hash'] ?? ''),
                    $this->identityHash($name, $dob, $mobile),
                )) {
                return null;
            }

            $session->update(['consumed_at' => now()]);

            AuditService::logModel('aadhaar_secure_qr_consumed', $session, [
                'provider' => self::PROVIDER,
                'last_four' => $session->aadhaar_last_four,
            ]);

            return $session;
        });
    }

    public function referenceHash(string $referenceId): string
    {
        return hash_hmac('sha256', $referenceId, (string) config('app.key'));
    }

    protected function validSession(?string $token): ?AadhaarVerificationSession
    {
        if (! $token) {
            return null;
        }

        return AadhaarVerificationSession::query()
            ->where('token_hash', hash('sha256', $token))
            ->where('provider', self::PROVIDER)
            ->where('status', AadhaarVerificationSession::STATUS_VERIFIED)
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>=', now())
            ->first();
    }

    protected function reader(): OfflineKycReader
    {
        return OfflineKycReader::create(
            certificates: config('services.aadhaar.offline_certificates', []),
            qrMaxAgeDays: config('services.aadhaar.secure_qr_max_age_days'),
        );
    }

    protected function namesMatch(?string $aadhaarName, string $submittedName): bool
    {
        $aadhaar = $this->normalizeName($aadhaarName);
        $submitted = $this->normalizeName($submittedName);

        return $aadhaar !== '' && hash_equals($aadhaar, $submitted);
    }

    protected function identityHash(string $name, string $dob, ?string $mobile): string
    {
        $digits = preg_replace('/\D/', '', (string) $mobile) ?? '';
        $value = $this->normalizeName($name).'|'.$dob.'|'.$digits;

        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    protected function normalizeName(?string $value): string
    {
        $value = mb_strtoupper((string) $value);
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    protected function dateOfBirthMatches(OfflineKyc $kyc, string $submittedDob): bool
    {
        try {
            $submitted = new \DateTimeImmutable($submittedDob);
        } catch (Throwable) {
            return false;
        }

        $aadhaarDob = $kyc->dob();
        if ($aadhaarDob) {
            return $aadhaarDob->format('Y-m-d') === $submitted->format('Y-m-d');
        }

        return $kyc->birthYear() !== null
            && $kyc->birthYear() === (int) $submitted->format('Y');
    }

    protected function mobileMatches(OfflineKyc $kyc, ?string $mobile): ?bool
    {
        if (! $mobile) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $mobile) ?? '';
        if (strlen($digits) !== 10) {
            return false;
        }

        if ($kyc->mobileLastFourDigits()) {
            return hash_equals($kyc->mobileLastFourDigits(), substr($digits, -4));
        }

        if ($kyc->hasMobile()) {
            return $kyc->matchesMobile($digits);
        }

        return null;
    }
}
