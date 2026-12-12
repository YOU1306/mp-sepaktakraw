<?php

namespace Tests\Feature;

use App\Mail\RegistrationSubmittedMail;
use App\Models\District;
use App\Models\RegistrationApplication;
use App\Models\VerificationCode;
use App\Services\AadhaarSecureQrService;
use App\Services\OtpService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Shakil\AadhaarOffline\Testing\Fixtures;
use Tests\TestCase;

class FederationRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aadhaar.offline_certificates' => [Fixtures::certificateFile()]]);
        $this->seed(RoleSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function district(): District
    {
        return District::create(['name' => 'Bhopal', 'code' => 'BPL']);
    }

    private function verifiedEmailToken(string $email): string
    {
        $result = OtpService::send(VerificationCode::CHANNEL_EMAIL, $email);
        OtpService::verify($result['token'], $result['test_code']);

        return $result['token'];
    }

    private function bearers(int $count = 7, bool $withSecretary = true): array
    {
        $bearers = [];
        for ($i = 0; $i < $count; $i++) {
            $bearers[] = [
                'name' => "Bearer $i",
                'contact' => '9876543210',
                'address' => 'Some address, Bhopal',
                'phone' => '0755123456',
                'email' => "bearer$i@example.com",
                'designation' => ($withSecretary && $i === 0) ? 'secretary' : 'member',
                'identity_verification_method' => 'manual',
                'identity_document' => UploadedFile::fake()->create("identity$i.pdf", 80, 'application/pdf'),
            ];

            if ($withSecretary && $i === 0) {
                $bearers[$i]['email_token'] = $this->verifiedEmailToken($bearers[$i]['email']);
            }
        }

        return $bearers;
    }

    public function test_association_registration_proceeds_directly_to_review_without_payment(): void
    {
        Storage::fake('local');
        Mail::fake();
        $district = $this->district();

        $response = $this->post(route('register.federation.store'), [
            'registration_number' => 'FED-REG-001',
            'district_id' => $district->id,
            'acknowledgement' => UploadedFile::fake()->create('ack.pdf', 100, 'application/pdf'),
            'office_bearers' => $this->bearers(7),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('registration_applications', [
            'type' => 'federation',
            'status' => 'under_review',
            'applicant_email' => 'bearer0@example.com',
            'billing_period' => null,
        ]);
        $this->assertDatabaseHas('federations', ['registration_number' => 'FED-REG-001']);

        $application = RegistrationApplication::first();
        $this->assertCount(7, $application->officeBearers);
        $this->assertNotNull($application->secretaryBearer);
        $this->assertCount(1, $application->documents); // acknowledgement
        $this->assertNotNull($application->submitted_at);
        $this->assertNull($application->payment);
        Mail::assertQueued(
            RegistrationSubmittedMail::class,
            fn (RegistrationSubmittedMail $mail) => $mail->hasTo('bearer0@example.com')
                && $mail->application->is($application),
        );
    }

    public function test_federation_requires_a_secretary(): void
    {
        Storage::fake('local');
        $district = $this->district();

        $this->post(route('register.federation.store'), [
            'registration_number' => 'FED-REG-002',
            'district_id' => $district->id,
            'billing_period' => 'quarterly',
            'acknowledgement' => UploadedFile::fake()->create('ack.pdf', 100, 'application/pdf'),
            'office_bearers' => $this->bearers(7, withSecretary: false),
        ])->assertSessionHasErrors('office_bearers');
    }

    public function test_federation_requires_minimum_seven_bearers(): void
    {
        Storage::fake('local');
        $district = $this->district();

        $this->post(route('register.federation.store'), [
            'registration_number' => 'FED-REG-003',
            'district_id' => $district->id,
            'billing_period' => 'quarterly',
            'acknowledgement' => UploadedFile::fake()->create('ack.pdf', 100, 'application/pdf'),
            'office_bearers' => $this->bearers(5),
        ])->assertSessionHasErrors('office_bearers');
    }

    public function test_association_registration_requires_verified_secretary_email(): void
    {
        Storage::fake('local');
        $district = $this->district();
        $bearers = $this->bearers();
        unset($bearers[0]['email_token']);

        $this->post(route('register.federation.store'), [
            'registration_number' => 'FED-REG-EMAIL',
            'district_id' => $district->id,
            'acknowledgement' => UploadedFile::fake()->create('ack.pdf', 100, 'application/pdf'),
            'office_bearers' => $bearers,
        ])->assertSessionHasErrors('office_bearers.0.email_token');
    }

    public function test_office_bearer_can_use_aadhaar_secure_qr_verification(): void
    {
        Storage::fake('local');
        $district = $this->district();
        $bearers = $this->bearers();
        $service = app(AadhaarSecureQrService::class);
        $challenge = $service->verify(
            Fixtures::secureQr(['name' => 'Bearer 0']),
            'Bearer 0',
            '1990-08-15',
            Fixtures::MOBILE,
            '127.0.0.1',
        );

        $bearers[0]['identity_verification_method'] = 'aadhaar_qr';
        $bearers[0]['aadhaar_dob'] = '1990-08-15';
        $bearers[0]['aadhaar_token'] = $challenge['token'];
        unset($bearers[0]['identity_document']);

        $this->post(route('register.federation.store'), [
            'registration_number' => 'FED-REG-004',
            'district_id' => $district->id,
            'billing_period' => 'quarterly',
            'acknowledgement' => UploadedFile::fake()->create('ack.pdf', 100, 'application/pdf'),
            'office_bearers' => $bearers,
        ])->assertRedirect();

        $this->assertDatabaseHas('office_bearers', [
            'email' => 'bearer0@example.com',
            'aadhaar_number_masked' => 'XXXX-XXXX-5678',
            'aadhaar_verification_status' => 'verified',
        ]);
    }
}
