<?php

namespace Tests\Feature\Admin;

use App\Models\Policy;
use App\Models\User;
use App\Services\Html\PolicyPage;
use App\Services\Images\DescriptionImageCleaner;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PolicyManagementTest extends TestCase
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
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function input(array $overrides = []): array
    {
        return [
            'heading' => 'Delivery & Returns',
            'description' => 'How {{store_name}} delivers.',
            'content' => '<h3>1. Delivery times</h3><p>Two days.</p><h3>2. Our refunds</h3><p>Write to <a href="mailto:{{support_email}}">{{support_email}}</a>.</p>',
            ...$overrides,
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function policies(): array
    {
        return ['privacy' => ['privacy'], 'terms' => ['terms'], 'shipping and refund' => ['shipping-refund']];
    }

    #[DataProvider('policies')]
    public function test_the_original_text_survives_an_unchanged_save(string $slug): void
    {
        $original = PolicyPage::find($slug);
        $before = $original->render();

        $this->assertStringNotContainsString('{{', $before['html']);
        $this->assertStringNotContainsString('%7B', $before['html']);

        $admin = $this->userWithRole('super-admin');
        $this->actingAs($admin)->get(route('admin.policies.edit', $slug))->assertOk()->assertSee($original->heading);
        $this->actingAs($admin)->put(route('admin.policies.update', $slug), [
            'heading' => $original->heading,
            'description' => $original->description,
            'content' => $original->content,
        ])->assertSessionHasNoErrors();

        $saved = PolicyPage::find($slug);
        $this->assertFalse($saved->isOriginal);
        $this->assertSame($before['sections'], $saved->render()['sections']);
        $this->assertSame(trim($before['html']), trim($saved->render()['html']));
    }

    public function test_a_saved_policy_is_what_customers_see(): void
    {
        $this->travelTo('2027-03-04 12:00:00');

        $this->actingAs($this->userWithRole('super-admin'))
            ->put(route('admin.policies.update', 'shipping-refund'), $this->input())
            ->assertSessionHas('status');

        $email = config('store.contact.email');
        $this->get(route('policies.shipping-refund'))
            ->assertOk()
            ->assertSee('Delivery &amp; Returns', false)
            ->assertSee('March 4, 2027')
            ->assertSee('How '.config('store.name').' delivers.')
            ->assertSee('<a href="mailto:'.$email.'">'.$email.'</a>', false)
            ->assertSee('<h2 id="rates">1. Delivery times</h2>', false)
            ->assertSee('<h2 id="returns">2. Our refunds</h2>', false)
            ->assertSee('<a href="#returns">Our refunds</a>', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Policy Updated']);
    }

    public function test_unsafe_html_is_removed(): void
    {
        $this->actingAs($this->userWithRole('super-admin'))
            ->put(route('admin.policies.update', 'terms'), $this->input(['content' => '<p onclick="x()">Fine</p><script>alert(1)</script>']));

        $this->assertSame('<p>Fine</p>', Policy::sole()->content);
    }

    public function test_empty_text_and_unknown_placeholders_are_refused(): void
    {
        $this->actingAs($this->userWithRole('super-admin'));

        foreach (['<p><br></p>', '<p>Write to {{suport_email}}</p>', '<a href="mailto:%7B%7Boops%7D%7D">x</a>'] as $content) {
            $this->put(route('admin.policies.update', 'terms'), $this->input(['content' => $content]))->assertSessionHasErrors('content');
        }

        $this->assertDatabaseEmpty('policies');
    }

    public function test_the_original_text_can_be_restored(): void
    {
        Policy::factory()->create(['slug' => 'terms', 'heading' => 'My Terms']);

        $this->actingAs($this->userWithRole('super-admin'))->delete(route('admin.policies.destroy', 'terms'));

        $this->get(route('policies.terms'))->assertDontSee('My Terms')->assertSee('Agreement to These Terms');
    }

    public function test_only_a_super_admin_can_manage_policies(): void
    {
        $this->put(route('admin.policies.update', 'terms'), $this->input())->assertRedirect(route('login'));

        $this->actingAs($this->userWithRole('admin'));
        $this->get(route('admin.policies.edit'))->assertForbidden();
        $this->put(route('admin.policies.update', 'terms'), $this->input())->assertForbidden();
        $this->delete(route('admin.policies.destroy', 'terms'))->assertForbidden();
    }

    public function test_images_in_a_policy_are_not_cleaned_up(): void
    {
        Storage::fake('public');
        $used = DescriptionImageCleaner::DIRECTORY.'/used.webp';
        $unused = DescriptionImageCleaner::DIRECTORY.'/unused.webp';
        Storage::disk('public')->put($used, 'x');
        Storage::disk('public')->put($unused, 'x');
        Policy::factory()->create(['content' => "<p><img src=\"/storage/{$used}\" alt=\"\"></p>"]);

        app(DescriptionImageCleaner::class)->deleteUnused([$used, $unused]);

        Storage::disk('public')->assertExists($used);
        Storage::disk('public')->assertMissing($unused);
    }
}
