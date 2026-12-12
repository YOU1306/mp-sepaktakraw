<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around MSG91's DLT-compliant Flow API. Local and test
 * environments use a non-delivery stub when no API key is configured.
 *
 * Indian DLT rules require every transactional SMS to map to an approved
 * template. Each message type therefore has its own MSG91 Flow template ID
 * (configurable in .env under services.msg91.templates). When a template is
 * configured the Flow API is called with the corresponding named variable.
 * Production fails closed when credentials or a template are missing.
 */
class SmsService
{
    /** Message types mapped to MSG91 Flow template IDs in config/services.php. */
    public const TPL_OTP = 'otp';

    public const TPL_APPROVED = 'approved';

    public const TPL_REJECTED = 'rejected';

    public const TPL_MEMBERSHIP_EXPIRY = 'membership_expiry';

    public static function isTestMode(): bool
    {
        return empty(config('services.msg91.auth_key'));
    }

    public static function send(
        string $phone,
        string $message,
        ?string $templateKey = null,
        ?string $templateValue = null,
    ): bool {
        if (self::isTestMode()) {
            if (app()->environment(['local', 'testing'])) {
                Log::info('SMS delivery skipped in test mode.', [
                    'phone' => self::maskedPhone($phone),
                    'template' => $templateKey,
                ]);

                return true;
            }

            Log::error('MSG91 is not configured for production delivery.');

            return false;
        }

        $templateId = $templateKey ? config("services.msg91.templates.$templateKey") : null;
        $variableName = $templateKey ? config("services.msg91.template_variables.$templateKey") : null;
        if (! $templateId || ! $variableName) {
            Log::error('MSG91 template configuration is missing.', ['template' => $templateKey]);

            return false;
        }

        $recipient = [
            'mobiles' => '91'.preg_replace('/\D/', '', $phone),
            (string) $variableName => $templateValue ?? $message,
        ];

        $response = Http::timeout(10)
            ->retry(2, 250, throw: false)
            ->withHeaders([
                'authkey' => (string) config('services.msg91.auth_key'),
                'accept' => 'application/json',
            ])
            ->post('https://control.msg91.com/api/v5/flow/', [
                'template_id' => $templateId,
                'short_url' => '0',
                'recipients' => [$recipient],
            ]);

        if (! $response->successful()) {
            Log::warning('MSG91 SMS delivery failed.', [
                'phone' => self::maskedPhone($phone),
                'template' => $templateKey,
                'status' => $response->status(),
            ]);
        }

        return $response->successful();
    }

    public static function sendOtp(string $phone, string $code): bool
    {
        return self::send(
            $phone,
            "Your verification code for MP Sepaktakraw registration is {$code}. Valid for 10 minutes. Do not share this code.",
            self::TPL_OTP,
            $code,
        );
    }

    protected static function maskedPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return '******'.substr($digits, -4);
    }
}
