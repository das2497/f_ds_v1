<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\User;
use App\Models\VendorProductCandidate;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SelectedProductsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('admin'));
    }

    private function candidate(string $title, array $attributes = [], ?bool $productActive = null): VendorProductCandidate
    {
        $candidate = VendorProductCandidate::create($attributes + [
            'vendor' => 'printful', 'vendor_external_id' => uniqid(), 'raw_payload' => [], 'title' => $title,
            'base_cost' => 15, 'status' => 'selected', 'selected_at' => now(),
        ]);

        if ($productActive !== null) {
            Product::create([
                'vendor_product_candidate_id' => $candidate->id, 'source_vendor' => $candidate->vendor, 'title' => $title,
                'slug' => 'p-'.uniqid(), 'price' => 20, 'is_active' => $productActive,
            ]);
        }

        return $candidate;
    }

    /** @return array<int, string> */
    private function titles(array $query = []): array
    {
        return $this->get(route('admin.products-selected', $query))->assertOk()
            ->viewData('candidates')->pluck('title')->all();
    }

    public function test_each_stage_shows_only_its_own_products_and_counts(): void
    {
        $this->candidate('Pending');
        $this->candidate('Draft', ['status' => 'listed'], false);
        $this->candidate('Live', ['status' => 'listed'], true);
        $this->candidate('Deleted', ['status' => 'listed']);
        $this->candidate('Discarded', ['status' => 'discarded']);

        foreach (['pending' => 'Pending', 'draft' => 'Draft', 'live' => 'Live', 'deleted' => 'Deleted'] as $stage => $title) {
            $this->assertSame([$title], $this->titles(['stage' => $stage]));
            $this->assertSame($stage, VendorProductCandidate::firstWhere('title', $title)->stage());
        }

        $this->assertCount(4, $this->titles());
        $this->get(route('admin.products-selected'))
            ->assertViewHas('stageCounts', ['pending' => 1, 'draft' => 1, 'live' => 1, 'deleted' => 1]);
    }

    public function test_search_source_cost_and_date_filters(): void
    {
        $this->candidate('Red Mug', ['vendor_external_id' => '4242']);
        $this->candidate('Lamp', ['vendor' => 'cj', 'base_cost' => 0]);
        $this->candidate('Old Bag', ['vendor' => 'cj', 'base_cost' => 150, 'selected_at' => now()->subDays(40)]);

        $this->assertSame(['Red Mug'], $this->titles(['q' => 'mug']));
        $this->assertSame(['Red Mug'], $this->titles(['q' => '4242']));
        $this->assertEqualsCanonicalizing(['Lamp', 'Old Bag'], $this->titles(['source' => 'cj']));
        $this->assertSame(['Lamp'], $this->titles(['cost' => 'missing']));
        $this->assertSame(['Red Mug'], $this->titles(['cost' => '10to25']));
        $this->assertSame(['Old Bag'], $this->titles(['cost' => 'over100']));
        $this->assertEqualsCanonicalizing(['Red Mug', 'Lamp'], $this->titles(['added' => '30']));
        $this->assertSame(['Lamp'], $this->titles(['source' => 'cj', 'added' => '30']));
    }

    public function test_sorting_and_unknown_values(): void
    {
        $this->candidate('B', ['base_cost' => 5]);
        $this->candidate('A', ['base_cost' => 9]);

        $this->assertSame(['A', 'B'], $this->titles(['sort' => 'title_asc']));
        $this->assertSame(['B', 'A'], $this->titles(['sort' => 'cost_asc']));
        $this->assertCount(2, $this->titles(['sort' => 'nope', 'stage' => 'nope', 'source' => 'x', 'per_page' => 9999]));
    }

    public function test_pages_keep_filters_and_an_emptied_last_page_redirects(): void
    {
        foreach (range(1, 26) as $i) {
            $this->candidate("Mug {$i}");
        }

        $this->assertCount(25, $this->titles(['q' => 'Mug']));
        $this->get(route('admin.products-selected', ['q' => 'Mug']))->assertSee('q=Mug&amp;page=2', false);

        VendorProductCandidate::first()->delete();
        $this->get(route('admin.products-selected', ['q' => 'Mug', 'page' => 2]))->assertRedirect();
    }

    public function test_a_listed_product_links_to_its_own_edit_page(): void
    {
        $candidate = $this->candidate('Live', ['status' => 'listed'], true);

        $this->get(route('admin.products-selected'))
            ->assertSee(route('admin.products.edit', $candidate->listing()), false)
            ->assertSee(route('products.show', $candidate->listing()), false);
    }

    public function test_no_matches_offers_to_clear_the_filters(): void
    {
        $this->candidate('Mug');

        $this->get(route('admin.products-selected', ['q' => 'zzz']))->assertSee('No products match these filters');
    }

    public function test_bulk_delete_removes_only_the_ticked_products_and_keeps_listed_ones(): void
    {
        $ticked = $this->candidate('Ticked');
        $this->candidate('Not ticked');
        $listed = $this->candidate('Listed', ['status' => 'listed'], true);

        $this->delete(route('admin.products-selected.bulk-destroy'), ['ids' => [$ticked->id, $listed->id]])
            ->assertSessionHas('status', '1 product removed from selection. 1 kept because it has a store product.');

        $this->assertEqualsCanonicalizing(['Not ticked', 'Listed'], VendorProductCandidate::pluck('title')->all());
    }

    public function test_bulk_delete_can_include_listed_products_without_deleting_the_store_product(): void
    {
        $listed = $this->candidate('Listed', ['status' => 'listed'], true);

        $this->delete(route('admin.products-selected.bulk-destroy'), ['ids' => [$listed->id], 'include_listed' => '1'])
            ->assertSessionHas('status');

        $this->assertSame(0, VendorProductCandidate::count());
        $this->assertSame(1, Product::count());
    }

    public function test_bulk_delete_needs_a_selection_and_admin_access(): void
    {
        $candidate = $this->candidate('Mug');

        $this->delete(route('admin.products-selected.bulk-destroy'))->assertSessionHasErrors('ids');

        $this->actingAs(User::factory()->create())
            ->delete(route('admin.products-selected.bulk-destroy'), ['ids' => [$candidate->id]])
            ->assertForbidden();

        $this->assertSame(1, VendorProductCandidate::count());
    }
}
