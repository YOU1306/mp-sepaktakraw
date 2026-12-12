<?php

namespace App\Http\Controllers;

use App\Exceptions\OtpDeliveryException;
use App\Models\VerificationCode;
use App\Services\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class VerificationController extends Controller
{
    public function send(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['required', 'in:phone,email'],
            'destination' => ['required', 'string', 'max:255'],
        ]);

        if ($validated['channel'] === VerificationCode::CHANNEL_PHONE
            && ! config('services.msg91.otp_enabled')) {
            return response()->json([
                'message' => 'Mobile OTP verification is not currently available.',
            ], 422);
        }

        if ($validated['channel'] === VerificationCode::CHANNEL_PHONE
            && ! preg_match('/^[6-9]\d{9}$/', $validated['destination'])) {
            return response()->json(['message' => 'Enter a valid 10-digit Indian mobile number first.'], 422);
        }

        if ($validated['channel'] === VerificationCode::CHANNEL_EMAIL
            && ! filter_var($validated['destination'], FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'Enter a valid email address first.'], 422);
        }

        $destination = OtpService::normalizeDestination($validated['channel'], $validated['destination']);
        $destinationHash = hash('sha256', $validated['channel'].'|'.$destination);
        $minuteKey = 'otp-send-minute:'.$destinationHash;
        $hourKey = 'otp-send-hour:'.$destinationHash;
        $ipKey = 'otp-send-ip:'.hash('sha256', (string) $request->ip());

        if (RateLimiter::tooManyAttempts($minuteKey, 3)
            || RateLimiter::tooManyAttempts($hourKey, 10)
            || RateLimiter::tooManyAttempts($ipKey, 20)) {
            return response()->json([
                'message' => 'Too many verification requests. Please wait before requesting another code.',
            ], 429);
        }

        RateLimiter::hit($minuteKey, 60);
        RateLimiter::hit($hourKey, 3600);
        RateLimiter::hit($ipKey, 3600);

        try {
            $result = OtpService::send($validated['channel'], $destination);
        } catch (OtpDeliveryException) {
            return response()->json([
                'message' => 'We could not send the verification code right now. Please try again shortly.',
            ], 503);
        }

        $response = [
            'token' => $result['token'],
            'message' => 'Verification code sent.',
        ];

        if ($result['test_code'] !== null) {
            $response['test_code'] = $result['test_code'];
        }

        return response()->json($response);
    }

    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $key = 'otp-verify-ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response()->json(['verified' => false, 'message' => 'Too many attempts. Please wait and try again.'], 429);
        }
        RateLimiter::hit($key, 60);

        $ok = OtpService::verify($validated['token'], $validated['code']);

        if (! $ok) {
            return response()->json(['verified' => false, 'message' => 'Incorrect or expired code.'], 422);
        }

        return response()->json(['verified' => true, 'message' => 'Verified.']);
    }
}
