<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Html\ProductStory;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductStoryTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $this->seed(RoleSeeder::class);

        return User::factory()->create()->assignRole($role);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        $product = Product::create($attributes + [
            'category_id' => Category::create(['name' => 'Kitchen', 'slug' => 'kitchen'])->id,
            'title' => 'Bamboo Board', 'slug' => 'bamboo-board', 'price' => 40, 'images' => ['/a.jpg', '/b.jpg'], 'is_active' => true,
        ]);
        $product->variants()->create(['sku' => 'BOARD-1', 'option_label' => 'Default', 'cost_price' => 8, 'stock_status' => 'in_stock', 'is_active' => true]);

        return $product;
    }

    /**
     * @param  array<int, array<string, string>>  $sections
     * @return array<string, mixed>
     */
    private function payload(Product $product, array $sections): array
    {
        return ['title' => $product->title, 'slug' => $product->slug, 'category_id' => $product->category_id, 'price' => 40, 'is_active' => '1', 'keep_images' => $product->images, 'story_sections' => $sections];
    }

    public function test_saved_sections_are_shown_escaped_with_the_products_photos(): void
    {
        $product = $this->product();

        $this->actingAs($this->userWithRole('admin'))->put(route('admin.products.update', $product), $this->payload($product, [
            ['icon' => 'droplet', 'heading' => 'Tidy  counters', 'text' => 'Catches <b>every</b> drop.'],
            ['icon' => 'stars', 'heading' => '', 'text' => ''],
            ['icon' => 'heart', 'heading' => '{{text}}', 'text' => 'Easy to love.'],
        ]))->assertSessionHasNoErrors();

        // MySQL reorders JSON keys, so only the content is compared.
        $this->assertEquals([
            ['icon' => 'droplet', 'heading' => 'Tidy counters', 'text' => 'Catches <b>every</b> drop.'],
            ['icon' => 'heart', 'heading' => '{{text}}', 'text' => 'Easy to love.'],
        ], $product->refresh()->story_sections);

        $html = ProductStory::render($product);
        $this->assertSame(2, substr_count($html, '<section class="story">'));
        $this->assertStringContainsString('bi bi-droplet', $html);
        $this->assertStringContainsString('src="/b.jpg"', $html);
        $this->assertStringContainsString('Catches &lt;b&gt;every&lt;/b&gt; drop.', $html);
        $this->assertStringContainsString('>{{text}}</h2>', $html);

        $this->get(route('products.show', $product))->assertOk()->assertSee($html, false);
        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee('value="Tidy counters"', false);
    }

    public function test_a_section_needs_both_a_heading_and_a_text(): void
    {
        $product = $this->product();

        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.products.update', $product), $this->payload($product, [['icon' => 'stars', 'heading' => 'Alone', 'text' => '']]))
            ->assertSessionHasErrors('story_sections.0.text');
    }

    public function test_a_product_without_sections_shows_none(): void
    {
        $this->get(route('products.show', $this->product()))->assertOk()->assertDontSee('product-story', false);
    }

    public function test_one_template_is_used_by_every_product_until_it_is_reset_or_emptied(): void
    {
        $product = $this->product(['story_sections' => [['icon' => 'stars', 'heading' => 'Hello', 'text' => 'World']]]);
        $this->actingAs($this->userWithRole('admin'));
        $this->get(route('admin.product-story.edit'))->assertOk()->assertSee('{{heading}}')->assertSee(route('products.show', $product));

        $this->put(route('admin.product-story.update'), ['html' => '<p>{{number}} {{heading}}</p>', 'css' => 'p{color:red}', 'js' => ''])->assertSessionHasNoErrors();
        $this->assertSame('<style>p{color:red}</style><div class="product-story"><p>1 Hello</p></div><script></script>', ProductStory::render($product));

        $this->put(route('admin.product-story.update'), ['html' => '', 'css' => '', 'js' => '']);
        $this->assertNull(ProductStory::render($product));

        $this->delete(route('admin.product-story.destroy'));
        $this->assertStringContainsString('<section class="story">', ProductStory::render($product));
    }

    public function test_employees_cannot_change_the_template(): void
    {
        $this->actingAs($this->userWithRole('employee'))
            ->put(route('admin.product-story.update'), ['html' => 'x', 'css' => '', 'js' => '']);

        $this->assertNotSame('x', ProductStory::template()['html']);
    }
}
