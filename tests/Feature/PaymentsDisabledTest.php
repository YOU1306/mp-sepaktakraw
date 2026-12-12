<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentsDisabledTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.enabled' => false]);
        $this->seed(RoleSeeder::class);
    }

    public function test_registration_pages_show_association_wording_without_fees_or_payment_actions(): void
    {
        District::create(['name' => 'Bhopal', 'code' => 'BPL']);

        $this->get(route('register'))
            ->assertOk()
            ->assertSee('District Association')
            ->assertDontSee('District Federation')
            ->assertDontSee('₹');

        $this->get(route('register.individual'))
            ->assertOk()
            ->assertDontSee('Registration Fee')
            ->assertDontSee('Continue to payment')
            ->assertDontSee('₹');

        $this->get(route('register.federation'))
            ->assertOk()
            ->assertSee('District Association Registration')
            ->assertDontSee('Registration Fee')
            ->assertDontSee('Continue to payment')
            ->assertDontSee('₹');
    }

    public function test_payment_and_renewal_endpoints_are_unavailable(): void
    {
        $this->get(route('register.payment', 'missing-reference'))->assertNotFound();
        $this->post(route('webhooks.payment'))->assertNotFound();

        $user = User::factory()->create([
            'user_id' => 'PLR000123',
            'must_change_password' => false,
            'membership_expires_at' => now()->subDay(),
        ]);
        $user->assignRole('user');

        $this->actingAs($user)->get(route('membership.renew'))->assertNotFound();
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }
}
