<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Html\ProductStory;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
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

    private function save(Product $product, string $pageSections): TestResponse
    {
        return $this->actingAs($this->userWithRole('admin'))->put(route('admin.products.update', $product), [
            'title' => $product->title, 'slug' => $product->slug, 'category_id' => $product->category_id, 'price' => 40,
            'is_active' => '1', 'keep_images' => $product->images, 'page_sections' => $pageSections,
        ]);
    }

    public function test_each_heading_becomes_a_section_with_its_rich_text_icon_and_photo(): void
    {
        $product = $this->product();

        $this->save($product, '<h3 class="bi-droplet evil">Tidy counters</h3><p>Catches <strong>every</strong> drop.<script>alert(1)</script></p><ul><li>Deep groove</li></ul>'
            .'<h3 class="bi-heart" style="color: #DC2626">Easy to love</h3><p><img src="/own.jpg" alt="Board &amp; knife"></p><p>{{heading}}</p>')->assertSessionHasNoErrors();

        $html = ProductStory::render($product->refresh());
        $this->assertSame(2, substr_count($html, '<section class="story">'));
        $this->assertStringContainsString('bi bi-droplet', $html);
        $this->assertStringContainsString('<p>Catches <strong>every</strong> drop.</p><ul><li>Deep groove</li></ul>', $html);
        $this->assertStringContainsString('src="/b.jpg" alt="Bamboo Board"', $html);
        $this->assertStringContainsString('src="/own.jpg" alt="Board &amp; knife"', $html);
        $this->assertStringContainsString('<span class="" style="display: block; color: #DC2626">Easy to love</span>', $html);
        $this->assertStringContainsString('<p>{{heading}}</p>', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
        $this->assertStringNotContainsString('evil', $html);

        $this->get(route('products.show', $product))->assertOk()->assertSee($html, false);
    }

    public function test_the_editor_starts_with_samples_that_are_not_saved_until_changed(): void
    {
        $product = $this->product();
        $sample = ProductStory::sampleSection();

        $this->save($product, $sample.'<h3 class="bi-gift">Real</h3><p>Words.</p>'.$sample)->assertSessionHasNoErrors();
        $this->assertSame('<h3 class="bi-gift">Real</h3><p>Words.</p>', $product->refresh()->page_sections);

        $this->save($product, ProductStory::sampleTemplate())->assertSessionHasNoErrors();
        $this->assertNull($product->refresh()->page_sections);
        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee(ProductStory::sampleTemplate());

        $this->save($product, str_replace('[Your section heading]', 'Half done', $sample))->assertSessionHasErrors('page_sections');

        $written = '<h3 class="bi-stars">Done</h3><p>Words.</p><ul><li>One</li></ul><p class="rte-card">Tip</p>'
            .'<table><tbody><tr><th>Size</th><td>8mm</td></tr></tbody></table><p class="rte-banner"><strong>Bye</strong></p>';
        $this->save($product, $written)->assertSessionHasNoErrors();
        $this->assertSame($written, $product->refresh()->page_sections);
    }

    public function test_a_product_without_sections_shows_none(): void
    {
        $this->get(route('products.show', $this->product()))->assertOk()->assertDontSee('product-story', false);
    }

    public function test_one_template_is_used_by_every_product_until_it_is_reset_or_emptied(): void
    {
        $product = $this->product(['page_sections' => '<h3>Hello</h3><p>World</p>']);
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
