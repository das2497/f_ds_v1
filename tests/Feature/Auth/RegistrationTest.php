<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_registration_screen_links_to_login_and_uses_new_password_autocomplete(): void
    {
        $response = $this->get('/register');

        $response->assertOk()
            ->assertSee(route('login'), false)
            ->assertSee('autocomplete="new-password"', false)
            ->assertSee('data-password-toggle', false);
    }

    public function test_failed_registration_keeps_the_name_and_email_and_shows_errors_inline(): void
    {
        $response = $this->from('/register')->followingRedirects()->post('/register', [
            'name' => 'Jordan Smith',
            'email' => 'jordan@example.com',
            'password' => 'password',
            'password_confirmation' => 'different',
            'terms' => '1',
        ]);

        $response->assertOk()
            ->assertSee('value="Jordan Smith"', false)
            ->assertSee('value="jordan@example.com"', false)
            ->assertSee('id="password-error"', false);
        $this->assertGuest();
    }

    public function test_registering_with_a_taken_email_offers_a_sign_in_link(): void
    {
        $existing = User::factory()->create();

        $response = $this->from('/register')->followingRedirects()->post('/register', [
            'name' => 'Jordan Smith',
            'email' => $existing->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertOk()->assertSee('Sign in instead');
        $this->assertGuest();
    }

    public function test_new_users_can_register(): void
    {
        $this->seed(RoleSeeder::class);

        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('account.dashboard', absolute: false));
    }
}
