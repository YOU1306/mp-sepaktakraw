<?php

namespace Tests\Feature;

use App\Models\AadhaarVerificationSession;
use App\Services\AadhaarSecureQrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Shakil\AadhaarOffline\Testing\Fixtures;
use Tests\TestCase;

class AadhaarVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.aadhaar.offline_certificates' => [Fixtures::certificateFile()]]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'qr_payload' => Fixtures::secureQr(),
            'name' => 'Asha Verma',
            'dob' => '1990-08-15',
            'mobile' => Fixtures::MOBILE,
            'consent' => true,
        ], $overrides);
    }

    public function test_consent_is_required_before_verifying_aadhaar_secure_qr(): void
    {
        $this->postJson(route('register.aadhaar.secure-qr.verify'), $this->payload([
            'consent' => false,
        ]))->assertUnprocessable()->assertJsonStructure(['errors' => ['consent']]);
    }

    public function test_signed_qr_is_verified_without_storing_raw_payload_or_full_aadhaar(): void
    {
        $payload = $this->payload();
        $response = $this->postJson(route('register.aadhaar.secure-qr.verify'), $payload)
            ->assertOk()
            ->assertJson([
                'verified' => true,
                'masked_aadhaar' => 'XXXX XXXX 5678',
            ])
            ->assertJsonStructure(['token', 'generated_at', 'expires_at'])
            ->json();

        $session = AadhaarVerificationSession::query()->firstOrFail();
        $raw = DB::table('aadhaar_verification_sessions')->where('id', $session->id)->first();
        $stored = json_encode($raw);

        $this->assertSame('5678', $session->aadhaar_last_four);
        $this->assertSame(AadhaarSecureQrService::PROVIDER, $session->provider);
        $this->assertSame(AadhaarVerificationSession::STATUS_VERIFIED, $session->status);
        $this->assertStringNotContainsString($payload['qr_payload'], $stored);
        $this->assertStringNotContainsString('Asha Verma', $stored);
        $this->assertStringNotContainsString(Fixtures::MOBILE, $stored);
        $this->assertNotEmpty($response['token']);
    }

    public function test_verified_session_is_bound_to_identity_and_single_use(): void
    {
        $service = app(AadhaarSecureQrService::class);
        $verification = $service->verify(
            Fixtures::secureQr(),
            'Asha Verma',
            '1990-08-15',
            Fixtures::MOBILE,
            '127.0.0.1',
        );

        $this->assertFalse($service->isVerifiedFor($verification['token'], 'Another Person', '1990-08-15', Fixtures::MOBILE));
        $this->assertNotNull($service->consumeVerifiedFor($verification['token'], 'Asha Verma', '1990-08-15', Fixtures::MOBILE));
        $this->assertNull($service->consumeVerifiedFor($verification['token'], 'Asha Verma', '1990-08-15', Fixtures::MOBILE));
    }

    public function test_invalid_signature_and_identity_mismatch_are_rejected(): void
    {
        $wrongCertificate = Fixtures::certificateFile('other-signer');
        config(['services.aadhaar.offline_certificates' => [$wrongCertificate]]);

        $this->postJson(route('register.aadhaar.secure-qr.verify'), $this->payload())
            ->assertUnprocessable();

        config(['services.aadhaar.offline_certificates' => [Fixtures::certificateFile()]]);
        $this->postJson(route('register.aadhaar.secure-qr.verify'), $this->payload([
            'name' => 'Different Person',
        ]))->assertUnprocessable();

        $this->assertDatabaseCount('aadhaar_verification_sessions', 0);
    }

    public function test_missing_certificate_fails_closed(): void
    {
        config(['services.aadhaar.offline_certificates' => []]);

        $this->postJson(route('register.aadhaar.secure-qr.verify'), $this->payload())
            ->assertStatus(503);

        $this->assertDatabaseCount('aadhaar_verification_sessions', 0);
    }
}
