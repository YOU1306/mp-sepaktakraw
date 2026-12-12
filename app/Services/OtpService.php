<?php

namespace App\Services;

use App\Exceptions\OtpDeliveryException;
use App\Mail\VerificationCodeMail;
use App\Models\VerificationCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class OtpService
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    /**
     * @return array{token: string, test_code: ?string}
     */
    public static function send(string $channel, string $destination, string $purpose = 'registration'): array
    {
        $destination = self::normalizeDestination($channel, $destination);
        $code = (string) random_int(100000, 999999);
        $token = Str::random(40);

        VerificationCode::query()
            ->where('channel', $channel)
            ->where('destination', $destination)
            ->where('purpose', $purpose)
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()]);

        $record = VerificationCode::create([
            'channel' => $channel,
            'destination' => $destination,
            'purpose' => $purpose,
            'code' => null,
            'code_hash' => Hash::make($code),
            'token' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        try {
            $testMode = false;

            if ($channel === VerificationCode::CHANNEL_PHONE) {
                $testMode = SmsService::isTestMode() && app()->environment(['local', 'testing']);
                if (! SmsService::sendOtp($destination, $code)) {
                    throw new OtpDeliveryException('SMS delivery is temporarily unavailable.');
                }
            } else {
                $mailer = (string) config('mail.default');
                $testMode = in_array($mailer, ['log', 'array'], true) && app()->environment(['local', 'testing']);

                if (in_array($mailer, ['log', 'array'], true) && ! $testMode) {
                    throw new OtpDeliveryException('Email delivery is not configured.');
                }

                Mail::to($destination)->send(new VerificationCodeMail($code));
            }
        } catch (Throwable $exception) {
            $record->delete();

            if ($exception instanceof OtpDeliveryException) {
                throw $exception;
            }

            throw new OtpDeliveryException('Verification code delivery failed.', previous: $exception);
        }

        return [
            'token' => $token,
            // Surfaced only when no real gateway is configured, so registration
            // is testable locally/pre-launch without a live SMS/mail account.
            'test_code' => $testMode ? $code : null,
        ];
    }

    public static function verify(string $token, string $code): bool
    {
        return DB::transaction(function () use ($token, $code): bool {
            $record = VerificationCode::query()
                ->where('token', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if (! $record || $record->isExpired() || $record->consumed_at || $record->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }

            if (! $record->code_hash || ! Hash::check($code, $record->code_hash)) {
                $record->increment('attempts');

                return false;
            }

            $record->update(['verified_at' => $record->verified_at ?? now()]);

            return true;
        });
    }

    /**
     * Server-side re-check at submission time: the token must correspond to a
     * verified code for exactly this channel + destination.
     */
    public static function isVerifiedFor(?string $token, string $channel, string $destination): bool
    {
        if (empty($token)) {
            return false;
        }

        return VerificationCode::where('token', hash('sha256', $token))
            ->where('channel', $channel)
            ->where('destination', self::normalizeDestination($channel, $destination))
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>=', now())
            ->exists();
    }

    public static function consumeVerifiedFor(?string $token, string $channel, string $destination): bool
    {
        if (empty($token)) {
            return false;
        }

        return DB::transaction(function () use ($token, $channel, $destination): bool {
            $record = VerificationCode::query()
                ->where('token', hash('sha256', $token))
                ->where('channel', $channel)
                ->where('destination', self::normalizeDestination($channel, $destination))
                ->whereNotNull('verified_at')
                ->whereNull('consumed_at')
                ->where('expires_at', '>=', now())
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return false;
            }

            $record->update(['consumed_at' => now()]);

            return true;
        });
    }

    public static function normalizeDestination(string $channel, string $destination): string
    {
        $destination = trim($destination);

        return $channel === VerificationCode::CHANNEL_EMAIL
            ? Str::lower($destination)
            : preg_replace('/\D/', '', $destination);
    }
}
