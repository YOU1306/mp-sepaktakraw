<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Shakil\AadhaarOffline\Security\CertificateStore;
use Shakil\AadhaarOffline\Testing\Fixtures;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductionHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_seeder_rejects_missing_credentials(): void
    {
        config([
            'bootstrap.super_admin.email' => null,
            'bootstrap.super_admin.password' => null,
        ]);

        $this->expectException(RuntimeException::class);
        (new SuperAdminSeeder)->run();
    }

    public function test_super_admin_must_change_a_strong_bootstrap_password(): void
    {
        Role::create(['name' => 'super-admin', 'guard_name' => 'web']);
        config([
            'bootstrap.super_admin.email' => 'administrator@example.gov.in',
            'bootstrap.super_admin.password' => 'Strong-Bootstrap-Password-2026!',
        ]);

        (new SuperAdminSeeder)->run();

        $account = User::query()->where('email', 'administrator@example.gov.in')->firstOrFail();
        $this->assertTrue($account->must_change_password);
        $this->assertTrue($account->hasRole('super-admin'));

        $account->update([
            'password' => Hash::make('User-Selected-Password-2026!'),
            'must_change_password' => false,
        ]);
        config(['bootstrap.super_admin.password' => 'Different-Bootstrap-Password-2026!']);

        (new SuperAdminSeeder)->run();

        $account->refresh();
        $this->assertTrue(Hash::check('User-Selected-Password-2026!', $account->password));
        $this->assertFalse($account->must_change_password);
    }

    public function test_production_readiness_fails_when_uidai_certificate_is_missing(): void
    {
        $this->configureProductionReadiness();
        config(['services.aadhaar.offline_certificates' => []]);

        $this->artisan('app:production-readiness --first-run')
            ->expectsOutputToContain('AADHAAR_OFFLINE_CERTIFICATES')
            ->assertFailed();
    }

    public function test_production_readiness_accepts_a_current_pinned_certificate(): void
    {
        $certificate = Fixtures::certificateFile();
        $description = CertificateStore::fromPaths([$certificate])->describe()[0];
        $fingerprint = str_replace(':', '', $description['fingerprint']);

        $this->configureProductionReadiness();
        config([
            'services.aadhaar.offline_certificates' => [$certificate],
            'services.aadhaar.offline_certificate_fingerprints' => [$fingerprint],
        ]);

        $this->artisan('app:production-readiness --first-run')->assertSuccessful();
    }

    private function configureProductionReadiness(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://portal.example.gov.in',
            'security.enforce_https' => true,
            'security.enforce_canonical_host' => true,
            'security.csp_enabled' => true,
            'session.secure' => true,
            'queue.default' => 'database',
            'cache.default' => 'database',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.username' => 'smtp-user',
            'mail.mailers.smtp.password' => 'smtp-secret',
            'mail.from.address' => 'noreply@example.gov.in',
            'bootstrap.super_admin.email' => 'administrator@example.gov.in',
            'bootstrap.super_admin.password' => 'Strong-Bootstrap-Password-2026!',
        ]);
    }
}
