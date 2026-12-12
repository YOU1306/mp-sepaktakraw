<?php

namespace Tests\Feature;

use App\Mail\RegistrationApprovedMail;
use App\Mail\RegistrationRejectedMail;
use App\Mail\RegistrationSubmittedMail;
use App\Models\District;
use App\Models\RegistrationApplication;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\AadhaarSecureQrService;
use App\Services\OtpService;
use App\Services\RegistrationReviewService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Shakil\AadhaarOffline\Testing\Fixtures;
use Tests\TestCase;

class IndividualRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aadhaar.offline_certificates' => [Fixtures::certificateFile()]]);
        $this->seed(RoleSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function verifiedToken(string $channel, string $destination): string
    {
        $result = OtpService::send($channel, $destination);
        OtpService::verify($result['token'], $result['test_code']);

        return $result['token'];
    }

    private function verifiedAadhaarToken(): string
    {
        $service = app(AadhaarSecureQrService::class);
        $result = $service->verify(
            Fixtures::secureQr(),
            'Asha Verma',
            '1990-08-15',
            Fixtures::MOBILE,
            '127.0.0.1',
        );

        return $result['token'];
    }

    private function validPayload(array $overrides = []): array
    {
        $district = District::create(['name' => 'Bhopal', 'code' => 'BPL']);

        return array_merge([
            'member_role' => 'player',
            'category' => 'junior',
            'name' => 'Asha Verma',
            'father_name' => 'Father Name',
            'mother_name' => 'Mother Name',
            'dob' => '1990-08-15',
            'sex' => 'male',
            'email' => 'player@example.com',
            'address' => '123 Test Street, Bhopal',
            'contact_number' => '9876543210',
            'district_id' => $district->id,
            'identity_verification_method' => 'aadhaar_qr',
            'aadhaar_token' => $this->verifiedAadhaarToken(),
            'marksheet' => UploadedFile::fake()->create('marksheet.pdf', 100, 'application/pdf'),
            'photo' => UploadedFile::fake()->image('photo.jpg'),
            'birth_certificate' => UploadedFile::fake()->create('birth.pdf', 100, 'application/pdf'),
            'email_token' => $this->verifiedToken(VerificationCode::CHANNEL_EMAIL, 'player@example.com'),
        ], $overrides);
    }

    public function test_registration_page_hides_mobile_and_aadhaar_otp_controls(): void
    {
        $this->get(route('register.individual'))
            ->assertOk()
            ->assertDontSee('data-channel="phone"', false)
            ->assertDontSee('Send UIDAI OTP')
            ->assertSee('Aadhaar Secure QR');
    }

    public function test_individual_registration_proceeds_directly_to_review_without_payment(): void
    {
        Storage::fake('local');
        Mail::fake();

        $response = $this->post(route('register.individual.store'), $this->validPayload());

        $response->assertRedirect();
        $this->assertDatabaseHas('registration_applications', [
            'type' => 'individual',
            'status' => 'under_review',
            'applicant_email' => 'player@example.com',
            'billing_period' => null,
        ]);
        $this->assertDatabaseHas('players', ['name' => 'Asha Verma', 'category' => 'junior', 'member_role' => 'player']);
        $this->assertDatabaseHas('players', [
            'aadhaar_number_masked' => 'XXXX-XXXX-5678',
            'aadhaar_verification_status' => 'verified',
        ]);

        $application = RegistrationApplication::first();
        $this->assertCount(3, $application->player->documents); // photo, marksheet, birth certificate
        $this->assertNotNull($application->submitted_at);
        $this->assertNull($application->payment);
        Mail::assertQueued(
            RegistrationSubmittedMail::class,
            fn (RegistrationSubmittedMail $mail) => $mail->hasTo('player@example.com')
                && $mail->application->is($application),
        );
    }

    public function test_official_registration_does_not_require_category_or_player_documents(): void
    {
        Storage::fake('local');

        $payload = $this->validPayload([
            'member_role' => 'coach',
            'category' => null,
        ]);
        unset($payload['marksheet'], $payload['birth_certificate']);

        $response = $this->post(route('register.individual.store'), $payload);

        $response->assertRedirect();
        $this->assertDatabaseHas('players', ['name' => 'Asha Verma', 'member_role' => 'coach', 'category' => null]);
    }

    public function test_applicant_can_choose_manual_identity_verification(): void
    {
        Storage::fake('local');
        $payload = $this->validPayload([
            'identity_verification_method' => 'manual',
            'identity_document' => UploadedFile::fake()->create('voter-id.pdf', 100, 'application/pdf'),
        ]);
        unset($payload['aadhaar_token']);

        $this->post(route('register.individual.store'), $payload)->assertRedirect();

        $this->assertDatabaseHas('players', [
            'name' => 'Asha Verma',
            'aadhaar_number_masked' => null,
            'aadhaar_verification_status' => 'pending',
        ]);
        $this->assertDatabaseHas('documents', ['kind' => 'identity_proof']);
    }

    public function test_postal_code_is_rejected_as_contact_number(): void
    {
        Storage::fake('local');

        $payload = $this->validPayload();
        $payload['contact_number'] = '462001';

        $this->post(route('register.individual.store'), $payload)
            ->assertSessionHasErrors('contact_number');
    }

    public function test_contact_number_rejects_alphabetic_characters(): void
    {
        Storage::fake('local');

        $payload = $this->validPayload();
        $payload['contact_number'] = '98765abcde';

        $this->post(route('register.individual.store'), $payload)
            ->assertSessionHasErrors('contact_number');
    }

    public function test_registration_requires_verified_email(): void
    {
        Storage::fake('local');

        $payload = $this->validPayload();
        $payload['email_token'] = 'not-a-real-token';

        $this->post(route('register.individual.store'), $payload)
            ->assertSessionHasErrors('email_token');
    }

    public function test_approval_creates_account_without_paid_membership_expiry_and_sends_credentials(): void
    {
        Storage::fake('local');
        Mail::fake();

        $this->post(route('register.individual.store'), $this->validPayload());
        $application = RegistrationApplication::first();
        $application->update(['status' => RegistrationApplication::STATUS_UNDER_REVIEW]);

        $reviewer = User::factory()->create(['user_id' => 'AD000001']);
        $reviewer->assignRole('admin');

        RegistrationReviewService::approve($application->fresh(), $reviewer);

        $this->assertDatabaseHas('users', ['email' => 'player@example.com']);
        $this->assertDatabaseHas('registration_applications', [
            'id' => $application->id,
            'status' => 'approved',
        ]);

        $account = User::where('email', 'player@example.com')->first();
        $this->assertTrue($account->hasRole('user'));
        $this->assertTrue($account->must_change_password);
        $this->assertStringStartsWith('PLR', $account->user_id);
        $this->assertNull($account->membership_expires_at);
        $this->assertNull($account->membership_period);

        Mail::assertQueued(
            RegistrationApprovedMail::class,
            fn (RegistrationApprovedMail $mail) => $mail->hasTo('player@example.com')
                && str_contains($mail->accountSetupUrl, '/reset-password/'),
        );
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'player@example.com']);
    }

    public function test_rejection_notifies_applicant(): void
    {
        Storage::fake('local');
        Mail::fake();

        $this->post(route('register.individual.store'), $this->validPayload());
        $application = RegistrationApplication::first();
        $application->update(['status' => RegistrationApplication::STATUS_UNDER_REVIEW]);

        $reviewer = User::factory()->create(['user_id' => 'AD000002']);
        $reviewer->assignRole('admin');

        RegistrationReviewService::reject($application->fresh(), $reviewer, 'Incomplete documents');

        $this->assertDatabaseHas('registration_applications', [
            'id' => $application->id,
            'status' => 'rejected',
        ]);
        Mail::assertSent(RegistrationRejectedMail::class);
    }
}
