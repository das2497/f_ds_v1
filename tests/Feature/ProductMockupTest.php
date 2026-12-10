<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VendorProductCandidate;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductMockupTest extends TestCase
{
    use RefreshDatabase;

    private const PRINT_FILE_URL = 'https://shop.test/storage/products/designs/front.png';

    private const MOCKUP_URL = 'https://printful-upload.s3-accelerate.amazonaws.com/tmp/mockup.jpg';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.printful.api_key' => 'test-key']);
    }

    private function admin(): User
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function candidate(array $designData = []): VendorProductCandidate
    {
        return VendorProductCandidate::create([
            'vendor' => 'printful',
            'vendor_external_id' => '71',
            'raw_payload' => ['title' => 'Tee', 'variants' => [['vendor_sku' => '4012', 'option_label' => 'White / S']]],
            'title' => 'Tee',
            'base_cost' => 10,
            'variant_count' => 1,
            'status' => 'selected',
            'design_data' => $designData,
        ]);
    }

    private function variant(?array $designData): ProductVariant
    {
        $category = Category::create(['name' => 'Fashion', 'slug' => 'fashion']);
        $product = Product::create([
            'category_id' => $category->id,
            'source_vendor' => 'printful',
            'vendor_product_candidate_id' => $this->candidate()->id,
            'title' => 'Tee',
            'slug' => 'tee',
            'price' => 25,
            'images' => ['https://files.cdn.printful.com/photo.jpg'],
            'is_active' => true,
        ]);

        return $product->variants()->create([
            'sku' => 'SHB-TEE-1', 'vendor_sku' => '4012', 'option_label' => 'White / S',
            'cost_price' => 10, 'stock_status' => 'in_stock', 'is_active' => true, 'design_data' => $designData,
        ]);
    }

    private function savedDesign(): array
    {
        return ['front' => ['print_file_url' => self::PRINT_FILE_URL, 'canvas_json' => [], 'width' => 1800, 'height' => 2400]];
    }

    private function fakePrintful(): void
    {
        Http::fake([
            'api.printful.com/mockup-generator/create-task/*' => Http::response(['code' => 200, 'result' => ['task_key' => 'gt-123', 'status' => 'pending']]),
            'api.printful.com/mockup-generator/task*' => Http::response(['code' => 200, 'result' => [
                'task_key' => 'gt-123',
                'status' => 'completed',
                'mockups' => [['placement' => 'front', 'variant_ids' => [4012], 'mockup_url' => self::MOCKUP_URL, 'extra' => []]],
            ]]),
            'printful-upload.s3-accelerate.amazonaws.com/*' => Http::response('jpeg-bytes', 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    public function test_a_variant_mockup_task_sends_the_saved_print_file_filling_the_print_area(): void
    {
        $this->fakePrintful();
        $variant = $this->variant($this->savedDesign());

        $this->actingAs($this->admin())
            ->postJson(route('admin.product-variants.mockup', $variant))
            ->assertOk()
            ->assertJson(['task_key' => 'gt-123']);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/mockup-generator/create-task/71')
            && $request['variant_ids'] === [4012]
            && $request['files'][0]['placement'] === 'front'
            && $request['files'][0]['image_url'] === self::PRINT_FILE_URL
            && $request['files'][0]['position'] === ['area_width' => 1800, 'area_height' => 2400, 'width' => 1800, 'height' => 2400, 'top' => 0, 'left' => 0]);
    }

    public function test_a_mockup_needs_a_saved_design(): void
    {
        Http::fake();
        $variant = $this->variant(null);

        $this->actingAs($this->admin())
            ->postJson(route('admin.product-variants.mockup', $variant))
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_a_candidate_mockup_uses_that_variants_draft_design(): void
    {
        $this->fakePrintful();
        $candidate = $this->candidate(['4012' => $this->savedDesign()]);

        $this->actingAs($this->admin())
            ->postJson(route('admin.candidates.mockup', $candidate), ['vendor_sku' => '4012'])
            ->assertOk()
            ->assertJson(['task_key' => 'gt-123']);
    }

    public function test_printfuls_rate_limit_is_reported_clearly(): void
    {
        Http::fake(['api.printful.com/*' => Http::response(['code' => 429, 'error' => ['message' => 'Too many requests']], 429)]);
        $variant = $this->variant($this->savedDesign());

        $this->actingAs($this->admin())
            ->postJson(route('admin.product-variants.mockup', $variant))
            ->assertStatus(429)
            ->assertJsonFragment(['message' => 'Printful only allows a few mockups per minute — wait a minute and try again.']);
    }

    public function test_a_completed_task_returns_its_mockups(): void
    {
        $this->fakePrintful();

        $this->actingAs($this->admin())
            ->getJson(route('admin.product-mockups.status', ['task_key' => 'gt-123']))
            ->assertOk()
            ->assertJson([
                'status' => 'completed',
                'mockups' => [['placement' => 'front', 'url' => self::MOCKUP_URL]],
            ]);
    }

    public function test_a_finished_mockup_can_be_added_to_the_product_gallery(): void
    {
        Storage::fake('public');
        $this->fakePrintful();
        $variant = $this->variant($this->savedDesign());
        $admin = $this->admin();

        $this->actingAs($admin)->getJson(route('admin.product-mockups.status', ['task_key' => 'gt-123']))->assertOk();

        $response = $this->actingAs($admin)
            ->postJson(route('admin.product-variants.mockup-image', $variant), ['task_key' => 'gt-123', 'index' => 0])
            ->assertOk();

        $images = $variant->product->fresh()->images;
        $this->assertCount(2, $images);
        $this->assertSame($response->json('url'), $images[1]);
        Storage::disk('public')->assertExists(ltrim(str_replace('/storage/', '', parse_url($images[1], PHP_URL_PATH)), '/'));
    }

    public function test_only_mockups_printful_returned_can_be_added(): void
    {
        Http::fake();
        $variant = $this->variant($this->savedDesign());

        $this->actingAs($this->admin())
            ->postJson(route('admin.product-variants.mockup-image', $variant), ['task_key' => 'never-fetched', 'index' => 0])
            ->assertNotFound();

        Http::assertNothingSent();
    }
}
