<?php

namespace Tests\Feature\Admin;

use App\Models\PrintfulAvailability;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PrintfulAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.printful.api_key' => 'test-key']);

        $variants = fn (array ...$regions) => Http::response(['result' => [
            'product' => ['id' => 1],
            'variants' => array_map(fn ($region, $i) => ['id' => $i, 'availability_regions' => $region], $regions, array_keys($regions)),
        ]]);

        Http::fake([
            'api.printful.com/products' => Http::response(['result' => array_map(
                fn ($id, $title) => ['id' => $id, 'title' => $title, 'variant_count' => 2],
                [1, 2, 3, 4],
                ['US Tee', 'Japan Tee', 'Mixed Tee', 'Broken Tee'],
            )]),
            'api.printful.com/products/1' => $variants(['US' => 'United States', 'EU' => 'Europe', 'EU_LV' => 'Latvia']),
            'api.printful.com/products/2' => $variants(['JP' => 'Japan']),
            'api.printful.com/products/3' => $variants(['US' => 'United States'], []),
            'api.printful.com/products/4' => Http::response([], 500),
        ]);
    }

    private function actingAsAdmin(): static
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $this->actingAs($user);
    }

    private function saved(string $id, int $us, int $total): void
    {
        PrintfulAvailability::create([
            'vendor_external_id' => $id, 'us_variants' => $us, 'total_variants' => $total, 'regions' => [], 'checked_at' => now(),
        ]);
    }

    public function test_the_sync_saves_coverage_and_survives_a_failing_product(): void
    {
        $this->saved('99', 1, 1); // no longer in the catalog

        $this->artisan('app:sync-printful-availability')->assertSuccessful();

        $this->assertSame(
            ['1' => [1, 1], '2' => [0, 1], '3' => [1, 2]],
            PrintfulAvailability::orderBy('vendor_external_id')->get()
                ->mapWithKeys(fn ($row) => [$row->vendor_external_id => [$row->us_variants, $row->total_variants]])->all(),
        );
        $this->assertSame(['United States', 'Europe'], PrintfulAvailability::firstWhere('vendor_external_id', '1')->regions);
    }

    public function test_the_sync_skips_recently_checked_products(): void
    {
        $this->saved('1', 1, 1);

        $this->artisan('app:sync-printful-availability')->assertSuccessful();

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/products/1'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/products/2'));
    }

    public function test_the_grid_hides_products_not_shipped_to_the_us_by_default(): void
    {
        $this->saved('1', 2, 2);
        $this->saved('2', 0, 2);
        $this->saved('3', 1, 2);

        $this->actingAsAdmin()->get(route('admin.products-research-printful'))
            ->assertOk()
            ->assertDontSee('Japan Tee')
            ->assertSee('Ships to US')
            ->assertSee('US: 1 of 2 variants')
            ->assertSee('US shipping unknown') // Broken Tee stays visible
            ->assertSee('3 results')
            ->assertSee('1 not shipped to the US hidden');
    }

    public function test_the_filter_can_be_turned_off(): void
    {
        $this->saved('2', 0, 2);

        $this->actingAsAdmin()->get(route('admin.products-research-printful', ['us' => 'all', 'q' => 'japan']))
            ->assertOk()
            ->assertSee('Japan Tee')
            ->assertSee('Not for US')
            ->assertSee('Not available for US')
            ->assertDontSee('hidden because');
    }

    public function test_an_unchecked_card_can_be_looked_up_on_demand(): void
    {
        $this->actingAsAdmin();

        $this->postJson(route('admin.products-research-printful.us-availability', '2'))
            ->assertOk()
            ->assertJson(['status' => 'none', 'label' => 'Not for US', 'title' => 'Available in: Japan']);
        $this->postJson(route('admin.products-research-printful.us-availability', '4'))->assertStatus(502);

        $this->assertSame(['2'], PrintfulAvailability::pluck('vendor_external_id')->all());
    }
}
