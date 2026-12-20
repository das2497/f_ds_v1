<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DescriptionImageCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const KEPT = 'products/descriptions/kept1.webp';

    private const REMOVED = 'products/descriptions/removed1.webp';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::disk('public')->put(self::KEPT, 'x');
        Storage::disk('public')->put(self::REMOVED, 'x');
    }

    private function html(string ...$paths): string
    {
        return '<p>Text</p>'.implode('', array_map(fn (string $path) => "<p><img src=\"/storage/{$path}\" alt=\"\"></p>", $paths));
    }

    private function product(string $slug, string $description): Product
    {
        return Product::create([
            'source_vendor' => 'manual', 'title' => $slug, 'slug' => $slug, 'price' => 10,
            'images' => [], 'is_active' => false, 'description' => $description,
        ]);
    }

    public function test_an_image_removed_from_a_description_is_deleted_and_the_rest_stay(): void
    {
        $product = $this->product('one', $this->html(self::KEPT, self::REMOVED));

        $product->update(['title' => 'Only the title']);
        Storage::disk('public')->assertExists(self::REMOVED);

        $product->update(['description' => $this->html(self::KEPT)]);
        Storage::disk('public')->assertMissing(self::REMOVED);
        Storage::disk('public')->assertExists(self::KEPT);
    }

    public function test_an_image_another_product_shows_is_kept_until_the_last_one_drops_it(): void
    {
        $first = $this->product('one', $this->html(self::REMOVED));
        $second = $this->product('two', $this->html(self::REMOVED));

        $first->update(['description' => null]);
        Storage::disk('public')->assertExists(self::REMOVED);

        $second->delete();
        Storage::disk('public')->assertMissing(self::REMOVED);
    }

    public function test_a_rolled_back_edit_keeps_the_image(): void
    {
        $product = $this->product('one', $this->html(self::REMOVED));

        DB::beginTransaction();
        $product->update(['description' => null]);
        DB::rollBack();

        Storage::disk('public')->assertExists(self::REMOVED);
    }

    public function test_bulk_deleting_products_deletes_their_images(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->product('keeps', $this->html(self::KEPT));
        $product = $this->product('one', $this->html(self::KEPT, self::REMOVED));

        $this->actingAs($admin)->delete(route('admin.products.bulk-destroy'), ['ids' => [$product->id]])->assertRedirect();

        $this->assertModelMissing($product);
        Storage::disk('public')->assertMissing(self::REMOVED);
        Storage::disk('public')->assertExists(self::KEPT);
    }

    public function test_the_daily_prune_only_deletes_old_unused_uploads(): void
    {
        $this->product('one', $this->html(self::KEPT));
        Storage::disk('public')->put('products/gallery.webp', 'x');

        $this->artisan('app:prune-description-images')->assertSuccessful();
        Storage::disk('public')->assertExists(self::REMOVED);

        $this->travel(3)->days();
        $this->artisan('app:prune-description-images')->assertSuccessful();
        Storage::disk('public')->assertMissing(self::REMOVED);
        Storage::disk('public')->assertExists([self::KEPT, 'products/gallery.webp']);
    }

    public function test_the_daily_prune_keeps_images_in_page_sections(): void
    {
        $this->product('one', '<p>Text</p>')->update(['page_sections' => $this->html(self::KEPT)]);

        $this->travel(3)->days();
        $this->artisan('app:prune-description-images')->assertSuccessful();

        Storage::disk('public')->assertExists(self::KEPT);
        Storage::disk('public')->assertMissing(self::REMOVED);
    }

    public function test_an_image_is_deleted_once_neither_the_description_nor_the_page_sections_show_it(): void
    {
        $product = $this->product('one', $this->html(self::REMOVED));

        $product->update(['description' => null, 'page_sections' => $this->html(self::REMOVED)]);
        Storage::disk('public')->assertExists(self::REMOVED);

        $product->update(['page_sections' => null]);
        Storage::disk('public')->assertMissing(self::REMOVED);
    }
}
