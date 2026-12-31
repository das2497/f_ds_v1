@php
    use App\Services\Seo\StructuredData;

    $storeName = config('store.name');

    $metaDescription = 'Shop '.$storeName.' for quality home, electronics and everyday essentials. Secure Stripe checkout and fast, reliable delivery across the USA.';

    $homeSchema = [];
    if ($featuredProducts->isNotEmpty()) {
        $homeSchema[] = StructuredData::productList($featuredProducts, 'Featured products at '.$storeName);
    }
@endphp
<x-store-layout
    :description="$metaDescription"
    :canonical="route('home')"
    :schema="$homeSchema">

<section class="home-hero py-4" aria-label="Welcome">
  <div class="container">
    @php
      $heroMain = $heroPanels[\App\Models\HomepageHeroPanel::SLOT_MAIN];
      $heroPromos = $heroPanels->except(\App\Models\HomepageHeroPanel::SLOT_MAIN);
    @endphp
    <div class="home-hero-grid">
      <div class="home-hero-main" style="background-color: {{ $heroMain->background_color }}; --hero-text: {{ $heroMain->text_color }}">
        <div class="home-hero-main-copy">
          @if ($heroMain->eyebrow)
            <div class="home-hero-eyebrow">{{ $heroMain->eyebrow }}</div>
          @endif
          <h1 class="home-hero-title">{!! nl2br(e($heroMain->title), false) !!}</h1>
          @if ($heroMain->body)
            <p class="home-hero-lead">{{ $heroMain->body }}</p>
          @endif
          @if ($heroMain->link_label)
            <a href="{{ $heroMain->linkHref() }}" class="btn btn-accent btn-lg home-hero-cta">{{ $heroMain->link_label }}</a>
          @endif
        </div>
        <img src="{{ $heroMain->imageUrl() }}" alt="" class="home-hero-main-media" fetchpriority="high">
      </div>

      @foreach ($heroPromos as $promo)
        <a href="{{ $promo->linkHref() }}" class="home-hero-promo" style="background-color: {{ $promo->background_color }}; color: {{ $promo->text_color }}">
          <span class="home-hero-promo-copy">
            @if ($promo->eyebrow)
              <span class="home-hero-promo-eyebrow">{{ $promo->eyebrow }}</span>
            @endif
            <span class="home-hero-promo-title">{!! nl2br(e($promo->title), false) !!}</span>
            @if ($promo->link_label)
              <span class="home-hero-promo-link">{{ $promo->link_label }}</span>
            @endif
          </span>
          <img src="{{ $promo->imageUrl() }}" alt="" class="home-hero-promo-media" loading="lazy" decoding="async">
        </a>
      @endforeach
    </div>
  </div>
</section>

@php
  $outdoorCategory = $navCategories->first(fn ($c) => str_contains(strtolower($c->name), 'outdoor'));
  $featuredTabs = $featuredProducts->pluck('category')->filter()->unique('id')->values();
@endphp

@if ($navCategories->isNotEmpty())
<section class="home-block" aria-labelledby="home-categories">
  <div class="container">
    <div class="home-block__head">
      <h2 id="home-categories" class="home-block__title">Shop by Category</h2>
      <div class="home-block__actions">
        <div class="home-scroll-nav" aria-hidden="true">
          <button type="button" class="home-scroll-btn" data-scroll-target="homeCategoryRow" data-scroll-dir="-1" tabindex="-1"><i class="bi bi-chevron-left"></i></button>
          <button type="button" class="home-scroll-btn" data-scroll-target="homeCategoryRow" data-scroll-dir="1" tabindex="-1"><i class="bi bi-chevron-right"></i></button>
        </div>
        <a href="{{ route('products.index') }}" class="home-block__more">View All Categories <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
      </div>
    </div>
    <div class="home-category-row home-scroll-row" id="homeCategoryRow">
      @foreach ($navCategories as $category)
        <a href="{{ route('products.index', ['cat' => $category->slug]) }}" class="home-category-tile">
          <i class="bi {{ $category->icon ?: 'bi-grid' }}" aria-hidden="true"></i>
          <span>{{ $category->name }}</span>
        </a>
      @endforeach
    </div>
  </div>
</section>
@endif

@if ($homepageSections->isNotEmpty())
<section class="home-block" aria-labelledby="home-collections">
  <div class="container">
    <div class="home-block__head">
      <h2 id="home-collections" class="home-block__title">Shop by Collection</h2>
      <div class="home-block__actions">
        <div class="home-scroll-nav" aria-hidden="true">
          <button type="button" class="home-scroll-btn" data-scroll-target="homeCollectionRow" data-scroll-dir="-1" tabindex="-1"><i class="bi bi-chevron-left"></i></button>
          <button type="button" class="home-scroll-btn" data-scroll-target="homeCollectionRow" data-scroll-dir="1" tabindex="-1"><i class="bi bi-chevron-right"></i></button>
        </div>
        <a href="{{ route('products.index') }}" class="home-block__more">View All Collections <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
      </div>
    </div>
    <div class="home-collection-grid home-scroll-row" id="homeCollectionRow">
      @foreach ($homepageSections as $section)
        @php $coverItem = $section->items->firstWhere('image_path') ?? $section->items->first(); @endphp
        <div class="home-collection-card">
          <a href="{{ $section->link_url ? url($section->link_url) : route('products.index') }}" class="home-collection-card__media" aria-label="View all {{ $section->title }}">
            @if ($coverItem?->image_path)
              <img src="{{ asset('storage/'.$coverItem->image_path) }}" alt="" loading="lazy" decoding="async">
            @else
              <span class="ph-icon-wrap" aria-hidden="true"><i class="bi bi-bag-heart"></i></span>
            @endif
          </a>
          <div class="home-collection-card__body">
            <div class="min-w-0">
              <h3 class="home-collection-card__title">{{ $section->title }}</h3>
              @php $leadItem = $section->items->first(); @endphp
              <a href="{{ $leadItem->link_url ? url($leadItem->link_url) : route('products.index') }}" class="home-collection-card__pill">
                {{ $leadItem->label }}@if ($section->items->count() > 1) <span>+{{ $section->items->count() - 1 }} more</span>@endif
              </a>
            </div>
            <a href="{{ $section->link_url ? url($section->link_url) : route('products.index') }}" class="home-collection-card__arrow" aria-label="Shop {{ $section->title }}">
              <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </a>
          </div>
        </div>
      @endforeach
    </div>
  </div>
</section>
@endif

@if ($featuredProducts->isNotEmpty())
<section class="home-block" aria-labelledby="featured-products" data-featured-filter>
  <div class="container">
    <div class="home-block__head home-block__head--tabs">
      <h2 id="featured-products" class="home-block__title">Featured Products</h2>
      @if ($featuredTabs->count() > 1)
        <div class="home-tabs" role="group" aria-label="Filter featured products">
          <button type="button" class="home-tab active" aria-pressed="true" data-filter="">All</button>
          @foreach ($featuredTabs->take(6) as $tabCategory)
            <button type="button" class="home-tab" aria-pressed="false" data-filter="{{ $tabCategory->slug }}">{{ $tabCategory->name }}</button>
          @endforeach
        </div>
      @endif
      <a href="{{ route('products.index') }}" class="home-block__more">View All Products <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div>
    <div class="featured-products-grid">
      @foreach ($featuredProducts as $product)
        <div class="featured-products-grid__cell" data-category="{{ $product->category?->slug }}">
          <x-product-card :product="$product" :eager="$loop->index < 4" />
        </div>
      @endforeach
    </div>
  </div>
</section>
@endif

<section class="home-block" aria-label="{{ $outdoorCategory?->name ?? 'Deals' }}">
  <div class="container">
    <div class="home-banner">
      <i class="bi bi-tree-fill home-banner__deco home-banner__deco--1" aria-hidden="true"></i>
      <i class="bi bi-moon-stars-fill home-banner__deco home-banner__deco--2" aria-hidden="true"></i>
      <i class="bi bi-compass home-banner__deco home-banner__deco--3" aria-hidden="true"></i>
      <div class="home-banner__copy">
        @if ($outdoorCategory)
          <div class="home-banner__eyebrow">{{ $outdoorCategory->name }}</div>
          <h2 class="home-banner__title">Explore the Outdoors</h2>
          <p class="home-banner__lead">Gear, travel essentials and more for your next adventure.</p>
          <a href="{{ route('products.index', ['cat' => $outdoorCategory->slug]) }}" class="btn btn-light home-banner__cta">Shop Outdoor Deals <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        @else
          <div class="home-banner__eyebrow">Limited time</div>
          <h2 class="home-banner__title">Today's Best Deals</h2>
          <p class="home-banner__lead">Smart finds at even smarter prices.</p>
          <a href="{{ route('products.index', ['deals' => 1]) }}" class="btn btn-light home-banner__cta">Shop Deals <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        @endif
      </div>
    </div>
  </div>
</section>

<section class="home-block" aria-label="Why shop with {{ $storeName }}">
  <div class="container">
    <div class="home-trust">
      <div class="home-trust__item">
        <i class="bi bi-truck" aria-hidden="true"></i>
        <div><div class="home-trust__title">Fast US Delivery</div><div class="home-trust__text">Quick &amp; reliable shipping across the USA.</div></div>
      </div>
      <div class="home-trust__item">
        <i class="bi bi-shield-check" aria-hidden="true"></i>
        <div><div class="home-trust__title">Secure Checkout</div><div class="home-trust__text">Shop with confidence.</div></div>
      </div>
      <div class="home-trust__item">
        <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
        <div><div class="home-trust__title">Easy Returns</div><div class="home-trust__text"><a href="{{ route('policies.shipping-refund') }}">See our refund policy</a>.</div></div>
      </div>
      <div class="home-trust__item">
        <i class="bi bi-headset" aria-hidden="true"></i>
        <div><div class="home-trust__title">Dedicated Support</div><div class="home-trust__text">We're here to help you anytime.</div></div>
      </div>
    </div>
  </div>
</section>

@if ($trendingCategories->isNotEmpty())
<section class="home-block pb-5" aria-labelledby="home-trending">
  <div class="container">
    <div class="home-block__head">
      <h2 id="home-trending" class="home-block__title">Trending Now</h2>
      <a href="{{ route('products.index', ['sort' => 'trending']) }}" class="home-block__more">View All Trending <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div>
    <div class="home-trending-row">
      @foreach ($trendingCategories as $trending)
        <a href="{{ route('products.index', ['cat' => $trending['category']->slug, 'sort' => 'trending']) }}" class="home-trending-tile">
          <span class="home-trending-tile__media"><img src="{{ $trending['image'] }}" alt="" loading="lazy" decoding="async"></span>
          <span class="home-trending-tile__label">{{ $trending['category']->name }}</span>
        </a>
      @endforeach
    </div>
  </div>
</section>
@endif

</x-store-layout>
