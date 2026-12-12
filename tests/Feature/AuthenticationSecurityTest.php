<?php

namespace Tests\Feature;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Services\LoginSecurityService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_recovery_pages_and_email_flow_are_available(): void
    {
        Notification::fake();
        $user = User::factory()->create([
            'user_id' => 'PLR000101',
            'status' => User::STATUS_ACTIVE,
        ]);

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Reset your password');

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPassword::class);

        $this->get(route('password.reset', ['token' => 'test-token', 'email' => $user->email]))
            ->assertOk()
            ->assertSee('Choose a new password');
    }

    public function test_active_user_can_login_but_inactive_user_cannot(): void
    {
        $active = User::factory()->create([
            'user_id' => 'PLR000102',
            'status' => User::STATUS_ACTIVE,
        ]);
        $inactive = User::factory()->create([
            'user_id' => 'PLR000103',
            'status' => User::STATUS_INACTIVE,
        ]);

        $this->post(route('login'), [
            'user_id' => $active->user_id,
            'password' => 'password',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($active);

        $this->post(route('logout'));

        $this->post(route('login'), [
            'user_id' => $inactive->user_id,
            'password' => 'password',
        ])->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_repeated_failures_trigger_progressive_lockout(): void
    {
        $user = User::factory()->create([
            'user_id' => 'PLR000104',
            'status' => User::STATUS_ACTIVE,
        ]);
        $service = app(LoginSecurityService::class);

        foreach (range(1, 5) as $attempt) {
            $this->assertNull($service->authenticate($this->loginRequest($user->user_id, 'wrong-password')));
        }

        $this->assertNull($service->authenticate($this->loginRequest($user->user_id, 'password')));

        $this->travel(16)->minutes();

        $this->assertTrue($service->authenticate($this->loginRequest($user->user_id, 'password'))?->is($user));
    }

    public function test_password_reset_clears_previous_login_lockout(): void
    {
        $user = User::factory()->create([
            'user_id' => 'PLR000107',
            'status' => User::STATUS_ACTIVE,
        ]);
        $service = app(LoginSecurityService::class);

        foreach (range(1, 5) as $attempt) {
            $this->assertNull($service->authenticate($this->loginRequest($user->user_id, 'wrong-password')));
        }

        app(ResetUserPassword::class)->reset($user, [
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

        $this->assertTrue(
            $service->authenticate($this->loginRequest($user->user_id, 'NewPassword123!'))?->is($user),
        );
    }

    public function test_account_security_page_exposes_two_factor_setup(): void
    {
        $user = User::factory()->create([
            'user_id' => 'PLR000105',
            'status' => User::STATUS_ACTIVE,
        ]);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->get(route('account.security'))
            ->assertOk()
            ->assertSee('Enable two-factor authentication');
    }

    public function test_user_can_begin_two_factor_enrollment_after_password_confirmation(): void
    {
        $user = User::factory()->create([
            'user_id' => 'PLR000106',
            'status' => User::STATUS_ACTIVE,
        ]);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('two-factor.enable'))
            ->assertRedirect();

        $this->assertNotNull($user->fresh()->two_factor_secret);

        $this->actingAs($user->fresh())
            ->get(route('account.security'))
            ->assertOk()
            ->assertSee('Scan this QR code');
    }

    public function test_security_headers_are_added(): void
    {
        config(['security.csp_enabled' => true]);

        $this->get(route('home'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy');
    }

    public function test_production_https_and_canonical_host_enforcement(): void
    {
        config([
            'app.url' => 'https://official.example',
            'security.enforce_https' => true,
            'security.enforce_canonical_host' => false,
        ]);

        $this->get('/')
            ->assertRedirect('https://official.example/');

        config(['security.enforce_canonical_host' => true]);

        $this->withHeader('Host', 'lookalike.example')
            ->withServerVariables(['HTTPS' => 'on'])
            ->get('/')
            ->assertStatus(421);
    }

    protected function loginRequest(string $userId, string $password): Request
    {
        return Request::create('/login', 'POST', [
            'user_id' => $userId,
            'password' => $password,
        ], server: ['REMOTE_ADDR' => '127.0.0.1']);
    }
}
