<?php

namespace Tests\Feature\Admin;

use App\Models\HomepageHeroPanel;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HomepageHeroManagementTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function validPayload(array $overrides = []): array
    {
        return $overrides + [
            'eyebrow' => 'New year sale',
            'title' => "Fresh start.\nBig savings.",
            'body' => 'Up to 40% off home essentials.',
            'link_label' => 'Shop the sale',
            'link_url' => '/products?deals=1',
            'background_color' => '#FFF4E5',
            'text_color' => '#1F2937',
        ];
    }

    public function test_the_homepage_shows_the_default_hero_until_an_admin_saves_one(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee("Smart finds.<br>\nAll in one place.", false)
            ->assertSee('Christmas deals')
            ->assertSee('images/hero/hero-pets.jpg', false);
    }

    public function test_an_admin_can_edit_the_main_hero_panel_and_the_homepage_shows_it(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.homepage-hero.update', 'main'), $this->validPayload())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->get(route('home'))
            ->assertSee("Fresh start.<br>\nBig savings.", false)
            ->assertSee('Up to 40% off home essentials.')
            ->assertSee('Shop the sale')
            ->assertSee('background-color: #FFF4E5', false)
            ->assertDontSee('Smart finds.');
    }

    public function test_a_promo_card_saves_without_a_description_and_escapes_its_title(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.homepage-hero.update', 'promo_top'), $this->validPayload(['title' => '<b>Gifts</b>']))
            ->assertSessionHasNoErrors();

        $panel = HomepageHeroPanel::firstWhere('slot', 'promo_top');
        $this->assertNull($panel->body);

        $this->get(route('home'))->assertSee('&lt;b&gt;Gifts&lt;/b&gt;', false);
    }

    public function test_an_uploaded_image_replaces_the_default_and_can_be_reverted(): void
    {
        Storage::fake('public');
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)->put(route('admin.homepage-hero.update', 'promo_bottom'), $this->validPayload([
            'image' => UploadedFile::fake()->image('dogs.jpg', 800, 400),
        ]))->assertSessionHasNoErrors();

        $imagePath = HomepageHeroPanel::firstWhere('slot', 'promo_bottom')->image_path;
        Storage::disk('public')->assertExists($imagePath);
        $this->get(route('home'))->assertSee('storage/'.$imagePath, false);

        $this->actingAs($admin)->put(route('admin.homepage-hero.update', 'promo_bottom'), $this->validPayload([
            'remove_image' => '1',
        ]))->assertSessionHasNoErrors();

        Storage::disk('public')->assertMissing($imagePath);
        $this->assertNull(HomepageHeroPanel::firstWhere('slot', 'promo_bottom')->image_path);
        $this->get(route('home'))->assertSee('images/hero/hero-pets.jpg', false);
    }

    public function test_a_title_and_valid_colors_are_required(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.homepage-hero.update', 'main'), $this->validPayload(['title' => '', 'background_color' => 'red']))
            ->assertSessionHasErrors(['title', 'background_color']);

        $this->assertDatabaseCount('homepage_hero_panels', 0);
    }

    public function test_an_unknown_slot_is_not_found(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->put('/admin/homepage-hero/sidebar', $this->validPayload())
            ->assertNotFound();
    }

    public function test_a_customer_cannot_edit_the_hero(): void
    {
        $this->actingAs($this->userWithRole('customer'))
            ->put(route('admin.homepage-hero.update', 'main'), $this->validPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('homepage_hero_panels', 0);
    }

    public function test_the_homepage_settings_page_shows_the_hero_forms(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->get(route('admin.homepage-settings.index'))
            ->assertOk()
            ->assertSee('Hero Banner')
            ->assertSee('Main banner')
            ->assertSee('Top promo card')
            ->assertSee('Bottom promo card');
    }
}
