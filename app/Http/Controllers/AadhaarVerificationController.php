<?php

namespace App\Http\Controllers;

use App\Exceptions\AadhaarAuthException;
use App\Services\AadhaarSecureQrService;
use App\Services\AadhaarVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Shakil\AadhaarOffline\Exceptions\ConfigurationException;
use Shakil\AadhaarOffline\Exceptions\InvalidSignatureException;
use Shakil\AadhaarOffline\Exceptions\MalformedPayloadException;

class AadhaarVerificationController extends Controller
{
    public function verifySecureQr(Request $request, AadhaarSecureQrService $service): JsonResponse
    {
        $validated = $request->validate([
            'qr_payload' => ['required', 'string', 'max:8000', 'regex:/^\d+$/'],
            'name' => ['required', 'string', 'max:255'],
            'dob' => ['required', 'date', 'before:today'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'consent' => ['accepted'],
        ], [
            'qr_payload.regex' => 'The scanned image is not an Aadhaar Secure QR code.',
            'consent.accepted' => 'Your voluntary consent is required for offline Aadhaar verification.',
        ]);

        $ipKey = 'aadhaar-secure-qr-ip:'.hash('sha256', (string) $request->ip());
        $payloadKey = 'aadhaar-secure-qr-payload:'.hash('sha256', $validated['qr_payload']);
        if (RateLimiter::tooManyAttempts($ipKey, 15)
            || RateLimiter::tooManyAttempts($payloadKey, 5)) {
            return response()->json([
                'message' => 'Too many Aadhaar QR verification attempts. Please wait before trying again.',
            ], 429);
        }

        RateLimiter::hit($ipKey, 3600);
        RateLimiter::hit($payloadKey, 3600);

        try {
            $result = $service->verify(
                $validated['qr_payload'],
                $validated['name'],
                $validated['dob'],
                $validated['mobile'] ?? null,
                $request->ip(),
            );
        } catch (ConfigurationException $exception) {
            report($exception);

            return response()->json([
                'message' => 'Aadhaar offline verification is not configured on this server. Please use the alternate identity document option.',
            ], 503);
        } catch (InvalidSignatureException|MalformedPayloadException) {
            return response()->json([
                'message' => 'This Secure QR could not be authenticated. Use a clear image from an original Aadhaar document or choose alternate ID.',
            ], 422);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'The Secure QR details do not match this application, or verification could not be completed.',
            ], 422);
        }

        return response()->json([
            ...$result,
            'verified' => true,
            'message' => 'UIDAI signature and application identity details verified offline.',
        ]);
    }

    public function send(Request $request, AadhaarVerificationService $service): JsonResponse
    {
        $validated = $request->validate([
            'aadhaar_number' => ['required', 'digits:12'],
            'consent' => ['accepted'],
        ]);

        $aadhaarKey = 'aadhaar-send:'.$service->aadhaarHash($validated['aadhaar_number']);
        $ipKey = 'aadhaar-send-ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($aadhaarKey, 3)
            || RateLimiter::tooManyAttempts($ipKey, 10)) {
            return response()->json([
                'message' => 'Too many Aadhaar verification requests. Please wait before trying again.',
            ], 429);
        }

        RateLimiter::hit($aadhaarKey, 3600);
        RateLimiter::hit($ipKey, 3600);

        try {
            $result = $service->sendOtp($validated['aadhaar_number'], $request->ip());
        } catch (AadhaarAuthException) {
            return response()->json([
                'message' => 'Aadhaar verification is temporarily unavailable. Please try again later.',
            ], 503);
        }

        return response()->json([
            ...$result,
            'message' => 'UIDAI has sent an OTP to the mobile number linked with this Aadhaar.',
        ]);
    }

    public function verify(Request $request, AadhaarVerificationService $service): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'otp' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $key = 'aadhaar-verify-ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response()->json(['verified' => false, 'message' => 'Too many attempts. Please wait and try again.'], 429);
        }
        RateLimiter::hit($key, 60);

        try {
            $verified = $service->verifyOtp($validated['token'], $validated['otp']);
        } catch (AadhaarAuthException) {
            return response()->json([
                'verified' => false,
                'message' => 'Aadhaar verification is temporarily unavailable. Please try again later.',
            ], 503);
        }

        if (! $verified) {
            return response()->json([
                'verified' => false,
                'message' => 'The OTP is incorrect, expired, or has already been used.',
            ], 422);
        }

        return response()->json(['verified' => true, 'message' => 'Aadhaar verified.']);
    }
}
