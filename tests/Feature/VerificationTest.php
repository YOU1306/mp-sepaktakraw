<?php

namespace Tests\Feature;

use App\Mail\VerificationCodeMail;
use App\Models\VerificationCode;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class VerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_otp_secrets_are_hashed_and_can_be_consumed_only_once(): void
    {
        $result = OtpService::send(VerificationCode::CHANNEL_PHONE, '9876543210');
        $record = VerificationCode::query()->firstOrFail();

        $this->assertNull($record->code);
        $this->assertNotSame($result['token'], $record->token);
        $this->assertSame(hash('sha256', $result['token']), $record->token);
        $this->assertNotNull($record->code_hash);
        $this->assertTrue(OtpService::verify($result['token'], $result['test_code']));
        $this->assertTrue(OtpService::isVerifiedFor($result['token'], 'phone', '9876543210'));
        $this->assertTrue(OtpService::consumeVerifiedFor($result['token'], 'phone', '9876543210'));
        $this->assertFalse(OtpService::consumeVerifiedFor($result['token'], 'phone', '9876543210'));
        $this->assertFalse(OtpService::isVerifiedFor($result['token'], 'phone', '9876543210'));
    }

    public function test_wrong_codes_are_limited(): void
    {
        $result = OtpService::send(VerificationCode::CHANNEL_PHONE, '9876543210');

        foreach (range(1, OtpService::MAX_ATTEMPTS) as $attempt) {
            $this->assertFalse(OtpService::verify($result['token'], '000000'));
        }

        $this->assertFalse(OtpService::verify($result['token'], $result['test_code']));
    }

    public function test_email_code_is_sent_with_the_configured_mailer(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $result = OtpService::send(VerificationCode::CHANNEL_EMAIL, 'PLAYER@EXAMPLE.COM');

        $this->assertNull($result['test_code']);
        $this->assertDatabaseHas('verification_codes', ['destination' => 'player@example.com']);
        Mail::assertSent(VerificationCodeMail::class, fn ($mail) => $mail->hasTo('player@example.com'));
    }

    public function test_msg91_flow_request_uses_header_template_and_named_variable(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response(['type' => 'success'], 200)]);
        config([
            'services.msg91.auth_key' => 'secret-auth-key',
            'services.msg91.templates.otp' => 'template-123',
            'services.msg91.template_variables.otp' => 'OTP',
        ]);

        $result = OtpService::send(VerificationCode::CHANNEL_PHONE, '9876543210');

        $this->assertNull($result['test_code']);
        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'https://control.msg91.com/api/v5/flow/'
                && $request->hasHeader('authkey', 'secret-auth-key')
                && $body['template_id'] === 'template-123'
                && $body['recipients'][0]['mobiles'] === '919876543210'
                && preg_match('/^\d{6}$/', $body['recipients'][0]['OTP']) === 1;
        });
    }

    public function test_send_endpoint_rate_limits_repeated_requests(): void
    {
        Mail::fake();

        foreach (range(1, 3) as $attempt) {
            $this->postJson(route('register.otp.send'), [
                'channel' => 'email',
                'destination' => 'rate-limit@example.com',
            ])->assertOk();
        }

        $this->postJson(route('register.otp.send'), [
            'channel' => 'email',
            'destination' => 'rate-limit@example.com',
        ])->assertStatus(429);
    }

    public function test_phone_otp_endpoint_is_disabled(): void
    {
        config(['services.msg91.otp_enabled' => false]);

        $this->postJson(route('register.otp.send'), [
            'channel' => 'phone',
            'destination' => '9876543210',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('verification_codes', 0);
    }
}
