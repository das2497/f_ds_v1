<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_login_screen_links_to_password_reset_and_registration(): void
    {
        $response = $this->get('/login');

        $response->assertOk()
            ->assertSee(route('password.request'), false)
            ->assertSee('Forgot password?')
            ->assertSee(route('register'), false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('data-password-toggle', false);
    }

    public function test_failed_login_keeps_the_email_and_shows_the_error_inline(): void
    {
        $user = User::factory()->create();

        $response = $this->from('/login')->followingRedirects()->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertOk()
            ->assertSee('value="'.$user->email.'"', false)
            ->assertSee('id="email-error"', false)
            ->assertSee(trans('auth.failed'));
        $this->assertGuest();
    }

    public function test_a_customer_is_redirected_to_their_account_dashboard_after_login(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('customer');

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('account.dashboard', absolute: false));
    }

    public function test_an_admin_is_redirected_to_the_admin_dashboard_after_login(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('admin');

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('admin.dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}
