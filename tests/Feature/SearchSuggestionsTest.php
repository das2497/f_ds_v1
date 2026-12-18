<?php

namespace Tests\Feature;

use App\Models\AnalyticsDemandLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Subcategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearchSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $title, array $attributes = []): Product
    {
        $category = Category::firstOrCreate(['slug' => 'electronics'], ['name' => 'Electronics']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'title' => $title,
            'slug' => str($title)->slug()->toString(),
            'price' => 1234.5,
            'images' => ['https://example.com/photo.jpg'],
            'is_active' => true,
        ], $attributes));
    }

    public function test_it_returns_matching_products_with_title_prefix_matches_first(): void
    {
        $lamp = $this->product('Lamp Deluxe');
        $this->product('Desk Lamp');
        $this->product('Coffee Mug');

        $response = $this->getJson(route('search.suggestions', ['q' => 'lamp']));

        $response->assertOk()->assertJsonCount(2, 'products');
        $response->assertJsonPath('products.0', [
            'title' => 'Lamp Deluxe',
            'price' => '$1,234.50',
            'image' => 'https://example.com/photo.jpg',
            'url' => route('products.show', $lamp),
        ]);
        $response->assertJsonPath('products.1.title', 'Desk Lamp');
    }

    public function test_it_finds_products_by_category_name_after_title_matches(): void
    {
        $this->product('Electronics Cleaning Kit');
        $this->product('Desk Lamp');
        $kitchen = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->product('Coffee Mug', ['category_id' => $kitchen->id]);

        $this->getJson(route('search.suggestions', ['q' => 'electronics']))
            ->assertJsonCount(2, 'products')
            ->assertJsonPath('products.0.title', 'Electronics Cleaning Kit')
            ->assertJsonPath('products.1.title', 'Desk Lamp');
    }

    public function test_the_results_page_finds_products_by_category_and_subcategory_name(): void
    {
        $lamp = $this->product('Desk Lamp');
        $lighting = Subcategory::create(['category_id' => $lamp->category_id, 'name' => 'Lighting', 'slug' => 'lighting']);
        $lamp->update(['subcategory_id' => $lighting->id]);
        $this->product('Phone Charger');

        $this->get(route('products.index', ['q' => 'lighting']))
            ->assertOk()
            ->assertSee('Desk Lamp')
            ->assertDontSee('Phone Charger');

        $this->get(route('products.index', ['q' => 'electronics']))
            ->assertSee('Desk Lamp')
            ->assertSee('Phone Charger');
    }

    public function test_words_match_separately_in_any_order(): void
    {
        $toys = Category::create(['name' => 'Toys & Games', 'slug' => 'toys-games']);
        $this->product('Water Gun', ['category_id' => $toys->id]);
        $this->product('Board Games Table');

        foreach (['toys games', 'games toys', 'toys & games', 'gun toys'] as $term) {
            $this->getJson(route('search.suggestions', ['q' => $term]))
                ->assertJsonCount(1, 'products')
                ->assertJsonPath('products.0.title', 'Water Gun');

            $this->get(route('products.index', ['q' => $term]))
                ->assertSee('Water Gun')
                ->assertDontSee('Board Games Table');
        }
    }

    public function test_titles_containing_every_word_rank_above_category_matches(): void
    {
        $toys = Category::create(['name' => 'Toys & Games', 'slug' => 'toys-games']);
        $this->product('Games Box for Toys');
        $this->travel(1)->minutes();
        $this->product('Water Gun', ['category_id' => $toys->id]);

        $this->getJson(route('search.suggestions', ['q' => 'toys games']))
            ->assertJsonPath('products.0.title', 'Games Box for Toys')
            ->assertJsonPath('products.1.title', 'Water Gun');
    }

    #[DataProvider('singularAndPluralTerms')]
    public function test_singular_and_plural_words_find_each_other(string $term, string $title): void
    {
        $this->product($title);

        $this->getJson(route('search.suggestions', ['q' => $term]))
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.title', $title);

        $this->get(route('products.index', ['q' => $term]))->assertSee($title);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function singularAndPluralTerms(): array
    {
        return [
            'plural finds singular' => ['lamps', 'Bedside Lamp'],
            'singular finds plural' => ['lamp', 'Bedside Lamps'],
            'plural ending in ies' => ['batteries', 'Spare Battery Pack'],
            'singular ending in y' => ['battery', 'Spare Batteries'],
            'several words' => ['desk lamps', 'Lamp for Desks'],
            'uppercase' => ['LAMPS', 'Bedside Lamp'],
        ];
    }

    #[DataProvider('termsThatAreNotPlurals')]
    public function test_words_that_only_look_plural_do_not_find_unrelated_products(string $term, string $title): void
    {
        $this->product($title);

        $this->getJson(route('search.suggestions', ['q' => $term]))->assertJsonCount(0, 'products');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function termsThatAreNotPlurals(): array
    {
        return [
            'gas' => ['gas', 'Garden Games'],
            'plus' => ['plus', 'Plug Adapter'],
            'men' => ['men', 'Manual Grinder'],
            'lens' => ['lens', 'Length Gauge'],
        ];
    }

    #[DataProvider('misspelledTerms')]
    public function test_misspelled_words_find_the_closest_product(string $term, string $corrected, string $title): void
    {
        $this->product($title);

        $this->getJson(route('search.suggestions', ['q' => $term]))
            ->assertJsonPath('corrected_term', $corrected)
            ->assertJsonPath('products.0.title', $title);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function misspelledTerms(): array
    {
        return [
            'swapped letters' => ['lmap', 'lamp', 'Desk Lamp'],
            'swapped first letters' => ['alptop', 'laptop', 'Laptop Stand'],
            'missing letter' => ['blnket', 'blanket', 'Wool Blanket'],
            'extra letter' => ['lammp', 'lamp', 'Desk Lamp'],
            'wrong letter' => ['lemp', 'lamp', 'Desk Lamp'],
            'two mistakes in a long word' => ['hedphoens', 'headphones', 'Wireless Headphones'],
            'misspelled plural' => ['lapms', 'lamp', 'Desk Lamp'],
            'three letters, swapped' => ['mgu', 'mug', 'Coffee Mug'],
            'three letters, vowel left out' => ['lmp', 'lamp', 'Desk Lamp'],
            'extra letter in a three-letter word' => ['mugg', 'mug', 'Coffee Mug'],
            'only the wrong word changes' => ['desk lmap', 'desk lamp', 'Desk Lamp'],
            'category name, half typed' => ['elctro', 'electronics', 'Desk Lamp'],
        ];
    }

    public function test_searches_that_find_something_are_not_corrected(): void
    {
        $this->product('Desk Lamp');
        $this->product('Camping Lantern');

        $this->getJson(route('search.suggestions', ['q' => 'lamp']))
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('corrected_term', null);
    }

    public function test_unrelated_words_and_hidden_products_are_not_suggested(): void
    {
        $this->product('Desk Lamp');
        $this->product('Secret Blanket', ['is_active' => false]);

        foreach (['zzqx', 'lma', 'blnket'] as $term) {
            $this->getJson(route('search.suggestions', ['q' => $term]))
                ->assertJsonCount(0, 'products')
                ->assertJsonPath('corrected_term', null);
        }
    }

    public function test_real_three_letter_words_are_not_turned_into_other_products(): void
    {
        $this->product('Baseball Cap');
        $this->product('Winter Coat');
        $this->product('Desk Lamp');

        foreach (['cup', 'cat', 'lap'] as $term) {
            $this->getJson(route('search.suggestions', ['q' => $term]))
                ->assertJsonCount(0, 'products')
                ->assertJsonPath('corrected_term', null);
        }
    }

    public function test_it_suggests_categories_and_subcategories_by_name(): void
    {
        $lamp = $this->product('Desk Lamp');
        $lighting = Subcategory::create(['category_id' => $lamp->category_id, 'name' => 'Home Lighting', 'slug' => 'home-lighting']);
        $lamp->update(['subcategory_id' => $lighting->id]);
        $home = Category::create(['name' => 'Home & Living', 'slug' => 'home-living', 'icon' => 'bi-house']);
        $this->product('Wool Blanket', ['category_id' => $home->id]);
        Category::create(['name' => 'Home Office', 'slug' => 'home-office']);

        $this->getJson(route('search.suggestions', ['q' => 'home']))
            ->assertJsonPath('categories.0', [
                'name' => 'Home & Living',
                'parent' => null,
                'icon' => 'bi-house',
                'url' => route('products.index', ['cat' => 'home-living']),
            ])
            ->assertJsonPath('categories.1.name', 'Home Lighting')
            ->assertJsonPath('categories.1.parent', 'Electronics')
            ->assertJsonPath('categories.1.url', route('products.index', ['cat' => 'electronics', 'sub' => 'home-lighting']))
            ->assertJsonMissing(['name' => 'Home Office']);
    }

    public function test_it_suggests_the_categories_of_matching_products(): void
    {
        $bedding = Category::create(['name' => 'Bed & Bath', 'slug' => 'bed-bath']);
        $hidden = Category::create(['name' => 'Hidden', 'slug' => 'hidden', 'is_active' => false]);
        $this->product('Insulated Curtains', ['category_id' => $bedding->id]);
        $this->product('Insulated Blinds', ['category_id' => $bedding->id]);
        $this->product('Insulated Bag', ['category_id' => $hidden->id]);

        $this->getJson(route('search.suggestions', ['q' => 'sul']))
            ->assertJsonCount(3, 'products')
            ->assertJsonCount(1, 'categories')
            ->assertJsonPath('categories.0.name', 'Bed & Bath');
    }

    public function test_the_results_page_shows_corrected_results_and_logs_the_original_search(): void
    {
        $this->product('Desk Lamp');

        $this->get(route('products.index', ['q' => 'lmap']))
            ->assertOk()
            ->assertSee('Desk Lamp')
            ->assertSeeText('No results for "lmap". Showing results for "lamp" instead.', false);

        $log = AnalyticsDemandLog::where('event_type', 'search')->sole();
        $this->assertSame('lmap', $log->search_term);
        $this->assertSame(0, (int) $log->results_count);
    }

    public function test_a_symbols_only_search_does_not_return_everything(): void
    {
        $this->product('Desk Lamp');

        $this->getJson(route('search.suggestions', ['q' => '&&']))->assertOk()->assertJsonCount(0, 'products');
    }

    public function test_category_matches_still_respect_the_other_filters(): void
    {
        $this->product('Desk Lamp', ['price' => 10]);
        $this->product('Studio Monitor', ['price' => 500]);
        $this->product('Retired Radio', ['price' => 10, 'is_active' => false]);

        $this->get(route('products.index', ['q' => 'electronics', 'max_price' => 100]))
            ->assertSee('Desk Lamp')
            ->assertDontSee('Studio Monitor')
            ->assertDontSee('Retired Radio');
    }

    public function test_it_hides_inactive_and_customizable_products(): void
    {
        $this->product('Hidden Lamp', ['is_active' => false]);
        $this->product('Custom Lamp', ['is_customizable' => true]);

        $this->getJson(route('search.suggestions', ['q' => 'lamp']))
            ->assertOk()
            ->assertJsonCount(0, 'products');
    }

    public function test_it_returns_at_most_six_products(): void
    {
        foreach (range(1, 8) as $number) {
            $this->product("Lamp {$number}");
        }

        $this->getJson(route('search.suggestions', ['q' => 'lamp']))->assertJsonCount(6, 'products');
    }

    public function test_it_rejects_terms_shorter_than_two_characters(): void
    {
        $this->getJson(route('search.suggestions', ['q' => 'l']))->assertJsonValidationErrorFor('q');
    }

    public function test_it_does_not_log_keystrokes_as_searches(): void
    {
        $this->product('Desk Lamp');

        $this->getJson(route('search.suggestions', ['q' => 'lamp']))->assertOk();

        $this->assertSame(0, AnalyticsDemandLog::count());
    }
}
