@php
    use App\Services\Html\ProductStory;
    use App\Services\Html\VariantPicker;
    use App\Services\Seo\StructuredData;

    $inStock = $product->variants->contains(fn ($v) => $v->stock_status !== 'out_of_stock');
    $defaultVariant = $product->variants->first(fn ($v) => $v->stock_status !== 'out_of_stock') ?? $product->variants->first();
    // The badge below must track whichever variant is actually selected —
    // not just whether *some* variant of the product is in stock — so a
    // shopper who picks an out-of-stock color doesn't see "In Stock" at the
    // top while "sold out" shows next to the swatches.
    $defaultVariantInStock = ($defaultVariant?->stock_status ?? 'out_of_stock') !== 'out_of_stock';
    $picker = VariantPicker::for($product);
    $defaultSelection = $picker['variants'][$defaultVariant?->id] ?? null;
    $variantOptions = $product->variants->map(fn ($v) => [
        'id' => $v->id,
        ...$picker['variants'][$v->id],
        'in_stock' => $v->stock_status !== 'out_of_stock',
        'price' => (float) ($v->price ?? $product->price),
    ])->values();
    // Where there are several sizes the shopper picks their own: one chosen
    // for them is easily missed and ends up as a wrong-size order.
    $mustChooseSize = $inStock && count($picker['size']['options'] ?? []) > 1;
    $sizePrompt = $mustChooseSize
        ? 'Select '.(preg_match('/^[aeiou]/i', $picker['size']['heading']) ? 'an ' : 'a ').mb_strtolower($picker['size']['heading'])
        : null;
    $pricesToChooseFrom = $mustChooseSize
        ? $variantOptions->where('in_stock', true)->where('color_key', $defaultSelection['color_key'])->pluck('price')
        : collect([(float) ($defaultVariant?->price ?? $product->price)]);
    $defaultPrice = $pricesToChooseFrom->min();
    $hasPriceRange = $pricesToChooseFrom->max() > $defaultPrice;

    $images = collect($product->images ?? [])->filter()->values();
    $isDiscounted = $product->compare_at_price && $product->compare_at_price > $defaultPrice;
    $percentOff = $isDiscounted ? round((1 - $defaultPrice / $product->compare_at_price) * 100) : null;
    $isWishlisted = auth()->user()?->wishlists()->where('product_id', $product->id)->exists() ?? false;

    $reviews = $product->reviews;
    $reviewsCount = $reviews->count();
    $averageRating = $reviewsCount ? $reviews->avg('rating') : null;
    $ratingBreakdown = collect([5, 4, 3, 2, 1])->map(function ($star) use ($reviews, $reviewsCount) {
        $count = $reviews->where('rating', $star)->count();

        return [
            'star' => $star,
            'count' => $count,
            'percent' => $reviewsCount ? round($count / $reviewsCount * 100) : 0,
        ];
    });
    $canReview = $product->isPurchasedBy(auth()->user());
    $hasReviewed = auth()->check() && $reviews->contains('user_id', auth()->id());

    $metaDescription = StructuredData::excerpt($product->meta_description, 160)
        ?: StructuredData::excerpt($product->description, 150)
        ?: $product->title.' — $'.number_format($product->price, 2).' at '.config('store.name').'. Secure Stripe checkout and fast, reliable delivery across the USA.';

    $freeShippingThreshold = config('store.free_shipping_threshold');
    $returnWindow = config('store.return_window_days');
    // Printful items are made to order, which the Shipping & Refund Policy
    // excludes from returns (unless damaged/defective) and promises to
    // state on the product page.
    $isReturnable = $product->source_vendor !== 'printful';

    $story = ProductStory::render($product);

    $crumbs = [['name' => 'Home', 'url' => route('home')]];
    if ($product->category) {
        $crumbs[] = ['name' => $product->category->name, 'url' => route('products.index', ['cat' => $product->category->slug])];
    }
    $crumbs[] = ['name' => $product->title, 'url' => route('products.show', $product)];
@endphp
<x-store-layout
    :title="$product->meta_title ?: $product->title"
    :description="$metaDescription"
    :canonical="route('products.show', $product)"
    :image="$images->first()"
    og-type="product"
    :schema="[StructuredData::product($product), StructuredData::breadcrumbs($crumbs)]">

<main>
<div class="container py-4">

  @error('product_variant_id')
    <div class="alert alert-danger">{{ $message }}</div>
  @enderror
  @if (session('status'))
    <div class="alert alert-success">{{ session('status') }}</div>
  @endif

  <nav aria-label="Breadcrumb" class="mb-4">
    <ol class="breadcrumb small mb-0">
      <li class="breadcrumb-item"><a href="{{ route('home') }}" class="text-muted-slate text-decoration-none">Home</a></li>
      @if ($product->category)
        <li class="breadcrumb-item">
          <a href="{{ route('products.index', ['cat' => $product->category->slug]) }}" class="text-muted-slate text-decoration-none">{{ $product->category->name }}</a>
        </li>
      @endif
      <li class="breadcrumb-item active" aria-current="page">{{ $product->title }}</li>
    </ol>
  </nav>

  {{-- Floated from lg up so the reviews sit under the gallery, beside the
       details, while phones still show them after the buy options. --}}
  <div class="row gy-5 gx-lg-5 d-lg-block clearfix">
    <div class="col-lg-6 float-lg-start">
      @include('store._product-gallery', ['returnWindowDays' => $isReturnable ? $returnWindow : null])
    </div>

    <div class="col-lg-6 float-lg-end">
      @if ($reviewsCount)
        <a href="#product-reviews" class="pdp-rating">
          <span class="star-rating-display" aria-hidden="true">
            @for ($i = 1; $i <= 5; $i++)
              <i class="bi {{ $i <= round($averageRating) ? 'bi-star-fill' : 'bi-star' }}"></i>
            @endfor
          </span>
          <span>Rated <strong>{{ number_format($averageRating, 1) }}/5</strong> from <strong>{{ number_format($reviewsCount) }}</strong> {{ $reviewsCount === 1 ? 'review' : 'reviews' }}</span>
        </a>
      @endif

      <h1 class="pdp-title">{{ $product->title }}</h1>

      <div class="d-flex align-items-center flex-wrap gap-2 mb-3">
        @if ($product->category)
          <a href="{{ route('products.index', ['cat' => $product->category->slug]) }}" class="pdp-category-pill">{{ $product->category->name }}</a>
        @endif
        <span data-stock-status aria-live="polite">
          @if ($defaultVariantInStock)
            <span class="text-success small"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> In Stock</span>
          @else
            <span class="text-danger small"><i class="bi bi-x-circle-fill" aria-hidden="true"></i> Out of Stock</span>
          @endif
        </span>
      </div>

      @if ($product->short_description)
        <p class="pdp-short-description">{{ $product->short_description }}</p>
      @endif

      <div class="pdp-price" data-price-wrap>
        <span class="product-card__price-current" data-current-price>
          <span class="visually-hidden">Price:</span>{{ $hasPriceRange ? 'From ' : '' }}${{ number_format($defaultPrice, 2) }}
        </span>
        <span class="pdp-price__compare" data-compare-price-wrap style="{{ $isDiscounted ? '' : 'display:none' }}">
          <span class="product-card__price-original">
            <span class="visually-hidden">Regular price:</span>${{ number_format((float) $product->compare_at_price, 2) }}
          </span>
          <span class="pdp-save-pill" data-percent-off>SAVE {{ $percentOff }}%</span>
        </span>
      </div>

      @if ($product->highlights)
        <ul class="pdp-highlights list-unstyled">
          @foreach ($product->highlights as $highlight)
            <li><i class="bi bi-patch-check-fill" aria-hidden="true"></i> {{ $highlight }}</li>
          @endforeach
        </ul>
      @endif

      {{-- The color swatch grid can grow quite wide (every variant gets its
           own thumbnail), so it lives in its own full-width form here rather
           than sharing a flex row with the wishlist button — otherwise the
           heart gets squeezed out and wraps onto an awkward line of its own
           below "Add to Cart". The quantity/cart/wishlist controls are kept
           together as their own block via the `form` attribute, which
           associates the (now sibling, not nested) inputs/button with
           #addToCartForm without needing to physically nest them inside it. --}}
      <form action="{{ route('cart.store') }}" method="POST" id="addToCartForm">
        @csrf
        <input type="hidden" name="product_variant_id" id="selectedVariantId" value="{{ $mustChooseSize ? '' : $defaultVariant?->id }}">

        @foreach (['color', 'size'] as $axis)
          @continue(! $picker[$axis])
          @php $hasPhotos = collect($picker[$axis]['options'])->contains(fn ($option) => $option['image']); @endphp
          <fieldset data-option-group="{{ $axis }}" class="{{ $loop->last || ! $picker['size'] ? 'mb-4' : 'mb-3' }}">
            <legend class="small fw-semibold mb-2 pdp-option-legend">{{ $picker[$axis]['heading'] }}: <span data-selected-{{ $axis }}>{{ $axis === 'size' && $mustChooseSize ? $sizePrompt : $defaultSelection[$axis] }}</span></legend>
            {{-- Long text lists scroll; photo swatches are all shown, or
                 on phones sit in one row that swipes sideways. --}}
            <div class="d-flex flex-wrap gap-2 {{ $hasPhotos ? 'pdp-options-row' : (count($picker[$axis]['options']) > 12 ? 'pdp-options-scroll' : '') }}" data-swatch-group="{{ $axis }}">
              @foreach ($picker[$axis]['options'] as $optionKey => $option)
                @php $isSelected = (string) $optionKey === $defaultSelection[$axis.'_key'] && ! ($axis === 'size' && $mustChooseSize); @endphp
                <button type="button" class="swatch-option {{ $option['image'] ? 'swatch-color-image' : 'swatch-color swatch-color--label' }} @if ($isSelected) active @endif @if ($option['sold_out']) is-sold-out @endif"
                        data-{{ $axis }}-key="{{ $optionKey }}"
                        data-option-name="{{ $picker[$axis]['heading'] }}: {{ $option['label'] }}"
                        title="{{ $option['label'] }}"
                        aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                        aria-label="{{ $picker[$axis]['heading'] }}: {{ $option['label'] }}{{ $option['sold_out'] ? ' (sold out)' : '' }}">@if ($option['image'])<img src="{{ $option['image'] }}" alt="" loading="lazy" decoding="async">@else{{ $option['label'] }}@endif</button>
              @endforeach
            </div>
          </fieldset>
        @endforeach
      </form>

      <div class="pdp-buy" data-pdp-actions>
        <div class="qty-stepper" data-qty-wrap>
          <button type="button" data-action="qty-decrease" aria-label="Decrease quantity">&minus;</button>
          <label for="qtyInput" class="visually-hidden">Quantity</label>
          <input type="text" id="qtyInput" value="1" name="quantity" form="addToCartForm" data-qty-input
                 inputmode="numeric" autocomplete="off" pattern="[0-9]*">
          <button type="button" data-action="qty-increase" aria-label="Increase quantity">+</button>
        </div>
        @auth
          <form class="pdp-buy__wishlist" action="{{ $isWishlisted ? route('wishlist.destroy', $product) : route('wishlist.store') }}" method="POST">
            @csrf
            @if ($isWishlisted) @method('DELETE') @endif
            <input type="hidden" name="product_id" value="{{ $product->id }}">
            <button type="submit" class="product-card__wishlist position-static" style="width:44px;height:44px"
                    aria-pressed="{{ $isWishlisted ? 'true' : 'false' }}"
                    aria-label="{{ $isWishlisted ? 'Remove from your wishlist' : 'Save to your wishlist' }}">
              <i class="bi {{ $isWishlisted ? 'bi-heart-fill text-danger' : 'bi-heart' }}" aria-hidden="true"></i>
            </button>
          </form>
        @else
          <a href="{{ route('login') }}" class="product-card__wishlist pdp-buy__wishlist position-static d-inline-flex align-items-center justify-content-center"
             style="width:44px;height:44px" aria-label="Sign in to save this product to your wishlist">
            <i class="bi bi-heart" aria-hidden="true"></i>
          </a>
        @endauth

        <button type="submit" form="addToCartForm" class="btn btn-accent pdp-buy__submit" data-buy-button @disabled(! $inStock || ! $defaultVariant)>
          <span data-buy-prompt @if (! $mustChooseSize) hidden @endif>{{ $sizePrompt }}</span>
          <span data-buy-label @if ($mustChooseSize) hidden @endif><i class="bi bi-cart3 me-2" aria-hidden="true"></i>Add to Cart</span>
        </button>
        <button type="submit" form="addToCartForm" name="redirect_to" value="checkout" class="btn pdp-btn-outline pdp-buy__submit" data-buy-button @disabled(! $inStock || ! $defaultVariant)>
          Buy Now
        </button>
      </div>
      <p class="small text-danger text-center mb-0" data-variant-message role="status"></p>

      <div class="pdp-payments">
        <span class="pdp-payments__label"><i class="bi bi-shield-lock" aria-hidden="true"></i> Secure checkout with Stripe</span>
        <x-payment-icons />
      </div>

      {{-- Native <details> so these open without JavaScript and stay
           searchable with the browser's find-in-page. --}}
      <div class="pdp-accordion">
        @if ($product->description)
          <details open>
            <summary><i class="bi bi-info-circle" aria-hidden="true"></i><h2>Details</h2></summary>
            <div class="pdp-accordion__body vendor-description rich-content">{!! $product->description !!}</div>
          </details>
        @endif
        <details>
          <summary><i class="bi bi-truck" aria-hidden="true"></i><h2>Delivery Information</h2></summary>
          <div class="pdp-accordion__body">
            <p>Free shipping on orders over ${{ number_format($freeShippingThreshold, 0) }}. Below that, the exact cost is shown at checkout before you pay.</p>
            <ul>
              <li>Standard: typically 5–7 business days after dispatch</li>
              <li>Express: typically 2–3 business days after dispatch</li>
            </ul>
            <a href="{{ route('policies.shipping-refund') }}#rates" class="text-accent">Shipping policy</a>
          </div>
        </details>
        <details>
          <summary><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i><h2>{{ $isReturnable ? $returnWindow.'-Day Returns' : 'Returns' }}</h2></summary>
          <div class="pdp-accordion__body">
            @if ($isReturnable)
              <p>Not satisfied? Contact us within {{ $returnWindow }} days of delivery and we'll send you return instructions.</p>
            @else
              <p>This item is made to order, so it can only be returned if it arrives damaged or defective. Contact us within 7 days of delivery for a replacement or full refund.</p>
            @endif
            <a href="{{ route('policies.shipping-refund') }}#returns" class="text-accent">Returns policy</a>
          </div>
        </details>
      </div>
    </div>

    <section class="col-lg-6 float-lg-start" aria-labelledby="product-reviews">
      <h2 id="product-reviews" class="h5 mb-3">Customer Reviews</h2>

      @if ($reviewsCount)
        <div class="row g-4 align-items-center mb-4">
          <div class="col-12 col-sm-4">
            <div class="display-5 fw-bold lh-1">{{ number_format($averageRating, 1) }}</div>
            <div class="star-rating-display fs-5 my-1" aria-hidden="true">
              @for ($i = 1; $i <= 5; $i++)
                <i class="bi {{ $averageRating && $i <= round($averageRating) ? 'bi-star-fill' : 'bi-star' }}"></i>
              @endfor
            </div>
            <div class="fw-semibold">
              {{ number_format($reviewsCount) }} Review{{ $reviewsCount === 1 ? '' : 's' }}
            </div>
          </div>
          <div class="col-12 col-sm-8">
            @foreach ($ratingBreakdown as $row)
              <div class="d-flex align-items-center gap-2 mb-2">
                <span class="d-inline-flex align-items-center gap-1 small" style="width:2.25rem">
                  <i class="bi bi-star-fill star-rating-display" aria-hidden="true"></i>{{ $row['star'] }}
                </span>
                <div class="rating-bar-track flex-grow-1" role="img" aria-label="{{ $row['count'] }} {{ $row['star'] }}-star review{{ $row['count'] === 1 ? '' : 's' }}">
                  <div class="rating-bar-fill" style="width: {{ $row['percent'] }}%"></div>
                </div>
                <span class="small text-muted-slate text-end" style="width:2.25rem">{{ number_format($row['count']) }}</span>
              </div>
            @endforeach
          </div>
        </div>
      @else
        <div class="pdp-reviews-empty mb-4">
          <i class="bi bi-chat-square-text" aria-hidden="true"></i>
          <p class="fw-semibold mb-1">No reviews yet</p>
          <p class="small text-muted-slate mb-0">Be the first to share what you think of this product.</p>
        </div>
      @endif

      @forelse ($reviews as $review)
        <div class="border-bottom pb-3 mb-3">
          <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div>
              <strong>{{ $review->user->name }}</strong>
              <span class="badge bg-success-subtle text-success ms-2 small">Verified Purchase</span>
            </div>
            <span class="small text-muted-slate">{{ $review->created_at->format('M j, Y') }}</span>
          </div>
          <div class="star-rating-display my-1" aria-label="Rated {{ $review->rating }} out of 5">
            @for ($i = 1; $i <= 5; $i++)
              <i class="bi {{ $i <= $review->rating ? 'bi-star-fill' : 'bi-star' }}" aria-hidden="true"></i>
            @endfor
          </div>
          <p class="mb-0 text-muted-slate">{{ $review->body }}</p>
        </div>
      @empty
        {{-- Nothing to show here; the "No reviews yet" message above already covers it. --}}
      @endforelse

      @auth
        @if ($hasReviewed)
          <p class="small text-muted-slate">You've already reviewed this product.</p>
        @elseif ($canReview)
          <div class="card-surface p-3 mt-4">
            <h3 class="h6 mb-3">Write a Review</h3>
            <form action="{{ route('reviews.store', $product) }}" method="POST">
              @csrf
              <div class="mb-3">
                <label class="small fw-semibold mb-2 d-block">Your Rating</label>
                <div class="star-rating-input" data-star-input>
                  <input type="hidden" name="rating" value="{{ old('rating') }}">
                  @for ($i = 1; $i <= 5; $i++)
                    <button type="button" class="star-input-btn" data-star="{{ $i }}" aria-label="Rate {{ $i }} star{{ $i > 1 ? 's' : '' }}">
                      <i class="bi {{ (int) old('rating') >= $i ? 'bi-star-fill' : 'bi-star' }}" aria-hidden="true"></i>
                    </button>
                  @endfor
                </div>
                @error('rating')
                  <div class="text-danger small mt-1">{{ $message }}</div>
                @enderror
              </div>
              <div class="mb-3">
                <label for="reviewBody" class="small fw-semibold mb-2 d-block">Your Review</label>
                <textarea name="body" id="reviewBody" class="form-control @error('body') is-invalid @enderror"
                          rows="3" maxlength="2000">{{ old('body') }}</textarea>
                @error('body')
                  <div class="invalid-feedback">{{ $message }}</div>
                @enderror
              </div>
              <button type="submit" class="btn btn-accent">Submit Review</button>
            </form>
          </div>
        @else
          <p class="small text-muted-slate">Only customers who have purchased this product can write a review.</p>
        @endif
      @else
        <p class="small text-muted-slate">
          <a href="{{ route('login') }}" class="text-accent">Sign in</a> to write a review.
        </p>
      @endauth
    </section>
  </div>

  {{-- Outside the container, so its background reaches both edges. --}}
  @if ($story)
</div>

{!! $story !!}

<div class="container pb-4">
  @endif

  @if ($related->isNotEmpty())
    <section class="{{ $story ? 'mt-4' : 'mt-5' }}" aria-labelledby="related-products">
      <h2 id="related-products" class="h4 mb-3">You May Also Like</h2>
      <div class="row g-4">
        @foreach ($related as $relatedProduct)
          <div class="col-6 col-md-3">
            <x-product-card :product="$relatedProduct" />
          </div>
        @endforeach
      </div>
    </section>
  @endif
</div>
</main>

{{-- Mirrors the main Add to Cart action once it scrolls out of view (see
     data-pdp-actions / IntersectionObserver in main.js) so shoppers who've
     scrolled down to the description or reviews don't have to scroll back
     up to buy. Submits the same #addToCartForm via the form attribute. --}}
<div class="pdp-sticky-bar" data-pdp-sticky-bar aria-hidden="true">
  <div class="container d-flex align-items-center gap-3 py-2">
    @if ($images->isNotEmpty())
      <img src="{{ $images->first() }}" alt="" class="pdp-sticky-bar__thumb" aria-hidden="true">
    @endif
    <div class="pdp-sticky-bar__info flex-grow-1">
      <div class="small fw-semibold text-truncate">{{ $product->title }}</div>
      <div class="product-card__price-current" data-sticky-price>{{ $hasPriceRange ? 'From ' : '' }}${{ number_format($defaultPrice, 2) }}</div>
    </div>
    <button type="submit" form="addToCartForm" class="btn btn-accent pdp-sticky-bar__submit" data-buy-button @disabled(! $inStock || ! $defaultVariant)>
      <span data-buy-prompt @if (! $mustChooseSize) hidden @endif>{{ $sizePrompt }}</span>
      <span data-buy-label @if ($mustChooseSize) hidden @endif><i class="bi bi-cart-plus me-1" aria-hidden="true"></i> <span class="d-none d-sm-inline">Add to </span>Cart</span>
    </button>
  </div>
</div>

{{-- Tapping (or clicking) the main photo opens it full-screen here — the
     desktop hover-zoom above has no equivalent on touch devices, so this is
     how a phone shopper gets a closer look. The page's own viewport meta
     allows pinch-to-zoom (never disabled site-wide), so once this overlay
     covers the screen the browser's native pinch/pan handles the actual
     magnifying — no custom gesture code needed. --}}
<script>
  (function () {
    var variants = @json($variantOptions);
    var compareAtPrice = @json($product->compare_at_price ? (float) $product->compare_at_price : null);
    var mustChooseSize = @json($mustChooseSize);
    var sizePrompt = @json($sizePrompt);
    var hiddenInput = document.getElementById('selectedVariantId');
    // Add to Cart, Buy Now and the sticky bar's button all submit
    // #addToCartForm via their `form` attribute from outside it.
    var submitButtons = document.querySelectorAll('[data-buy-button]');
    var message = document.querySelector('[data-variant-message]');
    var currentPriceEl = document.querySelector('[data-current-price]');
    var stickyPriceEl = document.querySelector('[data-sticky-price]');
    var comparePriceWrap = document.querySelector('[data-compare-price-wrap]');
    var percentOffEl = document.querySelector('[data-percent-off]');
    var stockStatusEl = document.querySelector('[data-stock-status]');
    if (!hiddenInput) return;

    // Mirrors the two states the badge is initially rendered with
    // server-side, so picking a different swatch doesn't leave the badge
    // stuck on whichever variant was selected on page load.
    function updateStockBadge(inStock) {
      if (!stockStatusEl) return;

      stockStatusEl.innerHTML = inStock
        ? '<span class="text-success small"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> In Stock</span>'
        : '<span class="text-danger small"><i class="bi bi-x-circle-fill" aria-hidden="true"></i> Out of Stock</span>';
    }

    // Keeps the displayed price in sync with whichever variant is selected,
    // falling back to the product's base price for variants without their
    // own override (see $variantOptions above). Until a size is chosen it is
    // given every variant still possible, and shows the lowest price.
    function updatePrice(candidates) {
      if (!candidates.length || !currentPriceEl) return;
      var prices = candidates.map(function (v) { return v.price; });
      var price = Math.min.apply(null, prices);
      var text = (Math.max.apply(null, prices) > price ? 'From $' : '$') + price.toFixed(2);
      currentPriceEl.innerHTML = '<span class="visually-hidden">Price:</span>' + text;
      if (stickyPriceEl) stickyPriceEl.textContent = text;

      var isDiscounted = compareAtPrice !== null && compareAtPrice > price;
      if (comparePriceWrap) comparePriceWrap.style.display = isDiscounted ? '' : 'none';
      if (isDiscounted && percentOffEl) {
        percentOffEl.textContent = 'SAVE ' + Math.round((1 - price / compareAtPrice) * 100) + '%';
      }
    }

    var colorButtons = document.querySelectorAll('[data-color-key]');
    var sizeButtons = document.querySelectorAll('[data-size-key]');
    var selectedColorEl = document.querySelector('[data-selected-color]');
    var selectedSizeEl = document.querySelector('[data-selected-size]');
    var sizeGroup = document.querySelector('[data-option-group="size"]');
    var defaultVariant = variantById(@json($defaultVariant?->id));
    var selectedColorKey = defaultVariant ? defaultVariant.color_key : '';

    function variantByOptions(colorKey, sizeKey) {
      return variants.find(function (v) { return v.color_key === colorKey && v.size_key === sizeKey; });
    }

    function setActive(btn, isActive) {
      btn.classList.toggle('active', isActive);
      btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
    }

    // Separate Color / Size pickers: highlights the chosen pair and disables
    // sizes the chosen color isn't made in. Sold-out sizes stay clickable so
    // the shopper can see which one is out. Products with a single picker
    // have a blank key for the other one. `sizeKey` is null until a size is
    // chosen.
    function updateOptionPickers(variant, sizeKey) {
      if (selectedColorEl) selectedColorEl.textContent = variant.color;
      if (selectedSizeEl) selectedSizeEl.textContent = sizeKey === null ? sizePrompt : variant.size;
      colorButtons.forEach(function (btn) { setActive(btn, btn.dataset.colorKey === variant.color_key); });
      sizeButtons.forEach(function (btn) {
        var match = variantByOptions(variant.color_key, btn.dataset.sizeKey);
        var soldOut = !!match && !match.in_stock;
        setActive(btn, btn.dataset.sizeKey === sizeKey);
        btn.disabled = !match;
        btn.classList.toggle('is-sold-out', soldOut);
        btn.title = match ? btn.textContent.trim() : 'Not available in ' + variant.color;
        btn.setAttribute('aria-label', btn.dataset.optionName + (soldOut ? ' (sold out)' : ''));
      });
    }

    // Swaps Add to Cart for "Select a size" while there is nothing to add.
    function updateBuyButtons(isChosen, canBuy) {
      submitButtons.forEach(function (btn) {
        var prompt = btn.querySelector('[data-buy-prompt]');
        var label = btn.querySelector('[data-buy-label]');
        btn.disabled = !canBuy;
        if (prompt) prompt.hidden = isChosen;
        if (label) label.hidden = !isChosen;
      });
      if (sizeGroup) sizeGroup.classList.remove('is-missing');
    }

    function selectVariant(variant) {
      if (!variant) return;
      hiddenInput.value = variant.id;
      selectedColorKey = variant.color_key;
      updateBuyButtons(true, variant.in_stock);
      if (message) message.textContent = variant.in_stock ? '' : 'This option is sold out — try another.';
      updateOptionPickers(variant, variant.size_key);
      showGalleryImage(variant.image);
      updatePrice([variant]);
      updateStockBadge(variant.in_stock);
    }

    // Shows a color without settling on any of its sizes. `note` says why a
    // size chosen earlier was dropped.
    function selectColorOnly(variant, note) {
      var sameColor = variants.filter(function (v) { return v.color_key === variant.color_key; });
      var available = sameColor.filter(function (v) { return v.in_stock; });

      hiddenInput.value = '';
      selectedColorKey = variant.color_key;
      updateBuyButtons(false, available.length > 0);
      if (message) message.textContent = available.length ? (note || '') : 'This option is sold out — try another.';
      updateOptionPickers(variant, null);
      showGalleryImage(variant.image);
      updatePrice(available.length ? available : sameColor);
      updateStockBadge(available.length > 0);
    }

    function variantById(id) {
      return variants.find(function (v) { return v.id === id; });
    }

    // Changing color keeps the chosen size when that color has it in stock.
    // Otherwise the shopper is asked again rather than quietly moved to a
    // different size.
    colorButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var current = variantById(parseInt(hiddenInput.value, 10));
        var sameSize = variantByOptions(btn.dataset.colorKey, current ? current.size_key : '');
        var candidates = Array.prototype.map.call(sizeButtons, function (sizeBtn) {
          return variantByOptions(btn.dataset.colorKey, sizeBtn.dataset.sizeKey);
        }).filter(Boolean);
        var firstInStock = candidates.find(function (v) { return v.in_stock; });

        if (mustChooseSize && !(sameSize && sameSize.in_stock)) {
          var shown = firstInStock || candidates[0];
          selectColorOnly(shown, current ? current.size + ' isn\'t available in ' + shown.color + ' — choose another.' : '');
          return;
        }
        selectVariant(sameSize && sameSize.in_stock ? sameSize : firstInStock || sameSize || candidates[0]);
      });
    });
    sizeButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        selectVariant(variantByOptions(selectedColorKey, btn.dataset.sizeKey));
      });
    });

    // Syncs the main photo and price to the default variant on load, since
    // the gallery otherwise starts on the product's first general photo
    // rather than the specific variant that's actually pre-selected.
    if (defaultVariant && mustChooseSize) {
      selectColorOnly(defaultVariant);
    } else {
      selectVariant(defaultVariant);
    }

    // The pre-selected photo can start out of view in the phone layout's row.
    var activeColor = document.querySelector('.pdp-options-row .active');
    if (activeColor) {
      var row = activeColor.parentElement;
      row.scrollLeft = activeColor.offsetLeft - row.offsetLeft - (row.clientWidth - activeColor.offsetWidth) / 2;
    }

    // Every buy button, the sticky bar's included, leads back to the sizes
    // until one is chosen.
    document.getElementById('addToCartForm').addEventListener('submit', function (event) {
      if (hiddenInput.value || !mustChooseSize) return;

      event.preventDefault();
      if (message) message.textContent = sizePrompt + ' to continue.';
      sizeGroup.classList.add('is-missing');
      sizeGroup.scrollIntoView({ block: 'center' });
      var firstSize = sizeGroup.querySelector('button:not(:disabled):not(.is-sold-out)');
      if (firstSize) firstSize.focus({ preventScroll: true });
    });
  })();

  (function () {
    document.querySelectorAll('[data-star-input]').forEach(function (group) {
      var hidden = group.querySelector('input[type="hidden"]');
      var buttons = Array.prototype.slice.call(group.querySelectorAll('.star-input-btn'));

      function render(value) {
        buttons.forEach(function (btn) {
          btn.querySelector('i').className = 'bi ' + (parseInt(btn.dataset.star, 10) <= value ? 'bi-star-fill' : 'bi-star');
        });
      }

      buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
          hidden.value = btn.dataset.star;
          render(parseInt(btn.dataset.star, 10));
        });
        btn.addEventListener('mouseenter', function () {
          render(parseInt(btn.dataset.star, 10));
        });
        btn.addEventListener('mouseleave', function () {
          render(parseInt(hidden.value, 10) || 0);
        });
      });
    });
  })();
</script>

</x-store-layout>
