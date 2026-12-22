<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\SocialLinks;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SocialLinksTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('super-admin');

        return $user;
    }

    public function test_the_default_profiles_show_in_the_footer_before_anything_is_saved(): void
    {
        $response = $this->get(route('home'));

        $response->assertOk();
        $response->assertSee('https://www.facebook.com/shobleyy', false);
        $response->assertSee('https://www.instagram.com/shob.ley/', false);
        $response->assertSee('https://www.tiktok.com/@shobley', false);
        $response->assertSee('https://www.youtube.com/@ShobleyUSA', false);
    }

    public function test_a_super_admin_can_change_and_hide_links(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('admin.social-links'))
            ->assertOk()
            ->assertSee('value="https://www.tiktok.com/@shobley"', false);

        $this->actingAs($admin)->put(route('admin.social-links.update'), [
            'facebook' => 'https://www.facebook.com/newpage',
            'instagram' => 'https://www.instagram.com/shob.ley/',
            'tiktok' => '',
            'youtube' => 'https://www.youtube.com/@ShobleyUSA',
        ])->assertRedirect()->assertSessionHas('status', 'Social media links updated.');

        $this->assertSame([
            'facebook' => 'https://www.facebook.com/newpage',
            'instagram' => 'https://www.instagram.com/shob.ley/',
            'youtube' => 'https://www.youtube.com/@ShobleyUSA',
        ], SocialLinks::active());

        $this->get(route('home'))
            ->assertSee('https://www.facebook.com/newpage', false)
            ->assertDontSee('tiktok.com/@shobley', false);
    }

    public function test_a_link_must_be_a_full_url(): void
    {
        $this->actingAs($this->superAdmin())->put(route('admin.social-links.update'), [
            'facebook' => 'facebook.com/shobleyy',
        ])->assertSessionHasErrors('facebook');
    }

    public function test_staff_who_are_not_super_admins_cannot_edit_links(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('admin.social-links.update'), ['facebook' => 'https://example.com'])
            ->assertForbidden();
    }
}
