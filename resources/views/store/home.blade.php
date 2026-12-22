@php
    use App\Services\Seo\StructuredData;

    $storeName = config('store.name');
    $freeShippingThreshold = config('store.free_shipping_threshold');

    $metaDescription = 'Shop '.$storeName.' for quality home, electronics and everyday essentials. Secure Stripe checkout, free shipping over $'.$freeShippingThreshold.' and fast, reliable delivery across the USA.';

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
    <div class="home-hero-grid">
      <div class="home-hero-main">
        <div class="home-hero-main-copy">
          <div class="home-hero-eyebrow">A world of smart finds</div>
          <h1 class="home-hero-title">Smart finds.<br>All in one place.</h1>
          <p class="home-hero-lead">Discover handpicked products across the {{ $storeName }} family of stores.</p>
          <a href="{{ route('products.index') }}" class="btn btn-accent btn-lg home-hero-cta">Explore our stores</a>
        </div>
        <img src="{{ asset('images/hero/hero-main.jpg') }}" alt="" class="home-hero-main-media" fetchpriority="high">
      </div>

      <a href="{{ route('products.index', ['deals' => 1]) }}" class="home-hero-promo home-hero-promo--holiday">
        <span class="home-hero-promo-copy">
          <span class="home-hero-promo-eyebrow">Holiday season</span>
          <span class="home-hero-promo-title">Christmas deals</span>
          <span class="home-hero-promo-link">Shop festive finds</span>
        </span>
        <img src="{{ asset('images/hero/hero-holiday.jpg') }}" alt="" class="home-hero-promo-media" loading="lazy" decoding="async">
      </a>

      <a href="{{ route('products.index', ['q' => 'pet']) }}" class="home-hero-promo home-hero-promo--pets">
        <span class="home-hero-promo-copy">
          <span class="home-hero-promo-eyebrow">Pet store</span>
          <span class="home-hero-promo-title">Happy paws.<br>Happy days.</span>
          <span class="home-hero-promo-link">Shop pet favorites</span>
        </span>
        <img src="{{ asset('images/hero/hero-pets.jpg') }}" alt="" class="home-hero-promo-media" loading="lazy" decoding="async">
      </a>
    </div>

    <ul class="home-hero-trust list-unstyled mb-0">
      <li><i class="bi bi-truck" aria-hidden="true"></i> Free shipping over ${{ $freeShippingThreshold }}</li>
      <li><i class="bi bi-house" aria-hidden="true"></i> US delivery</li>
      <li><i class="bi bi-shield-check" aria-hidden="true"></i> Secure checkout</li>
      <li><i class="bi bi-headset" aria-hidden="true"></i> Customer support</li>
    </ul>
  </div>
</section>

@if ($slides->isNotEmpty())
<section class="category-carousel-section py-4" aria-label="Featured categories">
  <div class="container">
    <div class="category-carousel" data-carousel>
      <button type="button" class="category-carousel-arrow category-carousel-arrow-prev" data-carousel-prev aria-label="Scroll categories left">
        <i class="bi bi-chevron-left" aria-hidden="true"></i>
      </button>
      <div class="category-carousel-track" data-carousel-track tabindex="0" role="region" aria-label="Featured category cards, scrollable">
      @foreach ($slides as $slide)
        @php
          $cardWidth = $carouselWidth ?? $slide->media_width ?? 300;
          $cardHeight = $carouselHeight ?? $slide->media_height ?? 300;
        @endphp
        <a href="{{ $slide->cta_link ?: route('products.index') }}"
           class="category-card"
           aria-label="{{ $slide->cta_label ?: 'Shop now' }}"
           style="background-color: {{ $slide->background_color ?: '#DBEAFE' }}; width: {{ $cardWidth }}px">
          <span class="category-card-media" style="height: {{ $cardHeight }}px">
            @if ($slide->media_path)
              @if ($slide->media_type === 'video')
                <video src="{{ asset('storage/'.$slide->media_path) }}"
                       autoplay muted loop playsinline aria-hidden="true"></video>
              @else
                <img src="{{ asset('storage/'.$slide->media_path) }}" alt="{{ $slide->headline ?: $slide->cta_label ?: $storeName }}"
                     loading="lazy" decoding="async">
              @endif
            @else
              <span class="ph-icon-wrap ph-icon-sm" aria-hidden="true">
                <i class="bi {{ $slide->media_type === 'video' ? 'bi-play-circle' : 'bi-bag-heart' }}"></i>
              </span>
            @endif
          </span>
        </a>
      @endforeach
      </div>
      <button type="button" class="category-carousel-arrow category-carousel-arrow-next" data-carousel-next aria-label="Scroll categories right">
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
      </button>
    </div>
  </div>
</section>
@endif

@if ($homepageSections->isNotEmpty())
<section class="py-4" aria-label="Shop by collection">
  <div class="container">
    <div class="row g-3">
      @foreach ($homepageSections as $section)
        <div class="col-6 col-lg-3">
          <div class="homepage-section-card card-surface p-3 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
              <h2 class="h6 fw-bold mb-0">{{ $section->title }}</h2>
              <a href="{{ $section->link_url ?: route('products.index') }}" class="text-muted-slate text-decoration-none" aria-label="View all {{ $section->title }}">
                <i class="bi bi-chevron-right" aria-hidden="true"></i>
              </a>
            </div>
            <div class="homepage-section-items">
              @foreach ($section->items as $item)
                <a href="{{ $item->link_url ?: route('products.index') }}" class="homepage-section-item">
                  <span class="homepage-section-item-media">
                    @if ($item->image_path)
                      <img src="{{ asset('storage/'.$item->image_path) }}" alt="{{ $item->label }}" loading="lazy" decoding="async">
                    @else
                      <span class="ph-icon-wrap ph-icon-sm" aria-hidden="true"><i class="bi bi-bag-heart"></i></span>
                    @endif
                  </span>
                  <span class="homepage-section-item-label">{{ $item->label }}</span>
                </a>
              @endforeach
            </div>
          </div>
        </div>
      @endforeach
    </div>
  </div>
</section>
@endif

<main class="container py-5">

  @if ($featuredProducts->isNotEmpty())
    <section class="mb-5" aria-labelledby="featured-products">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 id="featured-products" class="h4 mb-0">Featured Products</h2>
        <a href="{{ route('products.index') }}" class="text-accent text-decoration-none small fw-semibold">
          View All <i class="bi bi-arrow-right" aria-hidden="true"></i>
          <span class="visually-hidden">featured products</span>
        </a>
      </div>
      <div class="featured-products-grid">
        @foreach ($featuredProducts as $product)
          <x-product-card :product="$product" :eager="$loop->index < 4" />
        @endforeach
      </div>
    </section>
  @endif

  <section class="mb-2">
    <h2 class="visually-hidden">Our promise</h2>
    <div class="row g-4 text-center text-md-start align-items-center border-top border-bottom py-4" style="border-color:var(--color-border) !important">
      <div class="col-6 col-md-3">
        <i class="bi bi-leaf text-accent fs-4" aria-hidden="true"></i>
        <div class="fw-semibold">Better for You</div>
        <div class="small text-muted-slate">Quality products you'll love.</div>
      </div>
      <div class="col-6 col-md-3">
        <i class="bi bi-globe-americas text-accent fs-4" aria-hidden="true"></i>
        <div class="fw-semibold">Better for the Planet</div>
        <div class="small text-muted-slate">More sustainable choices.</div>
      </div>
      <div class="col-6 col-md-3">
        <i class="bi bi-heart text-accent fs-4" aria-hidden="true"></i>
        <div class="fw-semibold">Better Together</div>
        <div class="small text-muted-slate">A community that shops smart.</div>
      </div>
      <div class="col-6 col-md-3">
        <img src="{{ asset('images/logo.jpeg') }}" alt="{{ $storeName }}" width="84" height="28"
             style="height:28px;width:auto" loading="lazy" decoding="async">
        <div class="small text-muted-slate mt-1">Your world. Your finds.</div>
      </div>
    </div>
  </section>
</main>

</x-store-layout>
