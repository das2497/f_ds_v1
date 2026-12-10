<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\VendorProductCandidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomPrintMockupTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private function template(int $id, string $imageUrl): array
    {
        return [
            'template_id' => $id, 'image_url' => $imageUrl, 'background_url' => null, 'background_color' => '#ffffff',
            'printfile_id' => 1, 'template_width' => 1000, 'template_height' => 1000,
            'print_area_width' => 300, 'print_area_height' => 400, 'print_area_top' => 250, 'print_area_left' => 350,
            'is_template_on_front' => true, 'orientation' => 'any',
        ];
    }

    public function test_the_page_ships_each_variants_mockup_template_keyed_by_our_variant_id(): void
    {
        config(['services.printful.api_key' => 'test-key']);
        Http::fake(['api.printful.com/mockup-generator/templates/71' => Http::response(['code' => 200, 'result' => [
            'templates' => [
                $this->template(11, 'https://files.cdn.printful.com/white-front.png'),
                $this->template(12, 'https://files.cdn.printful.com/white-back.png'),
                $this->template(13, 'https://files.cdn.printful.com/black-front.png'),
                $this->template(14, 'https://files.cdn.printful.com/sleeve.png'),
            ],
            'variant_mapping' => [
                ['variant_id' => 4012, 'templates' => [['placement' => 'front', 'template_id' => 11], ['placement' => 'back', 'template_id' => 12], ['placement' => 'sleeve_left', 'template_id' => 14]]],
                ['variant_id' => 9999, 'templates' => [['placement' => 'front', 'template_id' => 13]]],
            ],
        ]])]);

        $candidate = VendorProductCandidate::create([
            'vendor' => 'printful', 'vendor_external_id' => '71', 'raw_payload' => [], 'title' => 'Tee',
            'base_cost' => 10, 'variant_count' => 1, 'status' => 'selected',
        ]);
        $product = Product::create([
            'source_vendor' => 'printful', 'vendor_product_candidate_id' => $candidate->id, 'title' => 'Tee', 'slug' => 'tee',
            'price' => 25, 'images' => [], 'is_active' => true, 'is_customizable' => true,
        ]);
        $variant = $product->variants()->create([
            'sku' => 'SHB-TEE-1', 'vendor_sku' => '4012', 'option_label' => 'White / S',
            'cost_price' => 10, 'price' => 25, 'stock_status' => 'in_stock', 'is_active' => true,
        ]);

        $html = $this->get(route('custom-prints.show', $product))->assertOk()->getContent();

        preg_match('/<script type="application\/json" class="js-design-config">(.*?)<\/script>/s', $html, $match);
        $mockup = json_decode($match[1], true)['mockup'];

        $this->assertSame([(string) $variant->id => ['front' => 11, 'back' => 12]], $mockup['variants']);
        $this->assertEqualsCanonicalizing([11, 12], array_keys($mockup['templates']));
        $this->assertSame('https://files.cdn.printful.com/white-front.png', $mockup['templates'][11]['image_url']);
    }
}
