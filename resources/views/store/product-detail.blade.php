@php
    use App\Services\Seo\StructuredData;

    $inStock = $product->variants->contains(fn ($v) => $v->stock_status !== 'out_of_stock');
    $defaultVariant = $product->variants->first(fn ($v) => $v->stock_status !== 'out_of_stock') ?? $product->variants->first();
    // The badge below must track whichever variant is actually selected —
    // not just whether *some* variant of the product is in stock — so a
    // shopper who picks an out-of-stock color doesn't see "In Stock" at the
    // top while "sold out" shows next to the swatches.
    $defaultVariantInStock = ($defaultVariant?->stock_status ?? 'out_of_stock') !== 'out_of_stock';
    // Shown next to "Variant:" when a swatch is selected, built from the
    // variant's own color + size when a color is set — falling back to its
    // name (option_label) when it isn't, since admins often leave color
    // blank, which used to hide the picker entirely for products (e.g.
    // bedding sets) that only vary by pattern name and size.
    $variantGroup = fn ($v) => $v->color ?: $v->option_label;
    $variantLabel = fn ($v) => collect([$variantGroup($v), $v->size])->filter()->implode(' / ') ?: 'Variant';
    $defaultSelectionLabel = $defaultVariant ? $variantLabel($defaultVariant) : null;
    // The swatch grid groups every same-color (or, lacking a color,
    // same-name) variant together (then by size) instead of showing them in
    // raw database order, which otherwise scatters e.g. "Black", "Grey",
    // "Black" across the grid at random.
    $swatchVariants = $product->variants->sortBy(fn ($v) => [$variantGroup($v), $v->size])->values();
    // Color and Size get separate pickers only when every variant has both
    // and each pair is unique; otherwise a pair couldn't identify a single
    // variant, so those products keep the one-swatch-per-variant grid.
    $optionKey = fn (?string $value) => mb_strtolower(trim((string) $value));
    $hasSplitOptions = $product->variants->count() > 1
        && $product->variants->every(fn ($v) => $optionKey($v->color) !== '' && $optionKey($v->size) !== '')
        && $product->variants->unique(fn ($v) => $optionKey($v->color).'|'.$optionKey($v->size))->count() === $product->variants->count();
    $colorOptions = $hasSplitOptions ? $swatchVariants->groupBy(fn ($v) => $optionKey($v->color)) : collect();
    // Clothing sizes run small to large; anything else sorts naturally, so
    // "iPhone 9" comes before "iPhone 11".
    $sizeRank = array_flip(['xxs', 'xs', 's', 'small', 'm', 'medium', 'l', 'large', 'xl', 'xxl', '2xl', 'xxxl', '3xl', '4xl', '5xl', '6xl']);
    $sizeOptions = $hasSplitOptions
        ? $product->variants->unique(fn ($v) => $optionKey($v->size))
            ->sort(fn ($a, $b) => [$sizeRank[$optionKey($a->size)] ?? 99] <=> [$sizeRank[$optionKey($b->size)] ?? 99]
                ?: strnatcasecmp($a->size, $b->size))
            ->mapWithKeys(fn ($v) => [$optionKey($v->size) => trim($v->size)])
        : collect();
    $variantOptions = $product->variants->map(fn ($v) => [
        'id' => $v->id,
        'color_key' => $optionKey($v->color),
        'size_key' => $optionKey($v->size),
        'color' => $v->color,
        'size' => $v->size,
        'label' => $variantLabel($v),
        'in_stock' => $v->stock_status !== 'out_of_stock',
        // Falls back to a same-group sibling's photo when this variant has
        // none of its own, matching the image shown on its swatch below.
        'image' => $v->image ?? $product->variants->first(fn ($sibling) => $variantGroup($sibling) === $variantGroup($v) && $sibling->image)?->image,
        'price' => (float) ($v->price ?? $product->price),
    ])->values();
    $defaultPrice = (float) ($defaultVariant?->price ?? $product->price);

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

<main class="container py-4">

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

  <div class="row gy-5 gx-lg-5">
    <div class="col-lg-6">
      <div class="pdp-gallery">
        <div class="pdp-gallery-stage">
          <div class="pdp-gallery-main" data-gallery-zoom
               @if ($images->isNotEmpty()) role="button" tabindex="0" aria-label="View larger image" @endif>
            @if ($images->isNotEmpty())
              <img src="{{ $images->first() }}" alt="{{ $product->title }}" data-gallery-main
                   fetchpriority="high" decoding="async">
            @else
              <div class="ph-icon-wrap" style="width:100%;height:100%" role="img" aria-label="No image available for {{ $product->title }}" data-gallery-main>
                <i class="bi bi-box-seam" aria-hidden="true"></i>
              </div>
            @endif
            @if ($isReturnable)
              <svg class="pdp-return-badge" viewBox="0 0 100 100" role="img" aria-label="{{ $returnWindow }}-day returns">
                <defs>
                  <path id="returnBadgeTop" d="M 17 50 A 33 33 0 0 1 83 50" />
                  <path id="returnBadgeBottom" d="M 9 50 A 41 41 0 0 0 91 50" />
                </defs>
                <circle cx="50" cy="50" r="50" fill="#fff" />
                <circle cx="50" cy="50" r="46" fill="none" stroke="currentColor" stroke-width="1.5" />
                <g fill="currentColor" font-weight="700" text-anchor="middle">
                  <text font-size="13"><textPath href="#returnBadgeTop" startOffset="50%">{{ $returnWindow }}-DAY</textPath></text>
                  <text font-size="13"><textPath href="#returnBadgeBottom" startOffset="50%">RETURNS</textPath></text>
                  <text x="50" y="59" font-size="26" font-weight="800">{{ $returnWindow }}</text>
                </g>
              </svg>
            @endif
          </div>

          @if ($images->count() + ($product->video_path ? 1 : 0) > 1)
            <button type="button" class="pdp-gallery-arrow pdp-gallery-arrow--prev" data-gallery-step="-1" aria-label="Previous image">
              <i class="bi bi-chevron-left" aria-hidden="true"></i>
            </button>
            <button type="button" class="pdp-gallery-arrow pdp-gallery-arrow--next" data-gallery-step="1" aria-label="Next image">
              <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </button>
          @endif
        </div>

        <div class="pdp-gallery-thumbs" role="group" aria-label="Product image and video thumbnails">
          @foreach ($images as $image)
            <button type="button" class="pdp-gallery-thumb @if ($loop->first) active @endif"
                    data-gallery-thumb data-type="image" data-image="{{ $image }}"
                    aria-label="Show image {{ $loop->iteration }} of {{ $images->count() }}"
                    aria-pressed="{{ $loop->first ? 'true' : 'false' }}">
              <img src="{{ $image }}" alt="{{ $product->title }} — view {{ $loop->iteration }}" loading="lazy" decoding="async">
            </button>
          @endforeach

          @if ($product->video_path)
            <button type="button" class="pdp-gallery-thumb pdp-gallery-thumb--video"
                    data-gallery-thumb data-type="video" data-video="{{ asset('storage/'.$product->video_path) }}"
                    aria-label="Play product video" aria-pressed="false">
              <img src="{{ $images->first() }}" alt="Product video thumbnail" loading="lazy" decoding="async">
              <span class="pdp-gallery-thumb__play" aria-hidden="true"><i class="bi bi-play-fill"></i></span>
            </button>
          @endif
        </div>
      </div>
    </div>

    <div class="col-lg-6">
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
          <span class="visually-hidden">Price:</span>${{ number_format($defaultPrice, 2) }}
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
        <input type="hidden" name="product_variant_id" id="selectedVariantId" value="{{ $defaultVariant?->id }}">

        @if ($hasSplitOptions)
          <fieldset class="mb-3">
            <legend class="small fw-semibold mb-2 pdp-option-legend">Color: <span data-selected-color>{{ $defaultVariant->color }}</span></legend>
            <div class="d-flex flex-wrap gap-2" data-swatch-group="color">
              @foreach ($colorOptions as $colorKey => $colorVariants)
                @php
                  $colorName = trim($colorVariants->first()->color);
                  $colorImage = $colorVariants->first(fn ($v) => $v->image)?->image;
                  $isSelectedColor = (string) $colorKey === $optionKey($defaultVariant->color);
                  $isColorSoldOut = $colorVariants->every(fn ($v) => $v->stock_status === 'out_of_stock');
                @endphp
                <button type="button" class="swatch-option {{ $colorImage ? 'swatch-color-image' : 'swatch-color swatch-color--label' }} @if ($isSelectedColor) active @endif @if ($isColorSoldOut) is-sold-out @endif"
                        data-color-key="{{ $colorKey }}"
                        title="{{ $colorName }}"
                        aria-pressed="{{ $isSelectedColor ? 'true' : 'false' }}"
                        aria-label="Color: {{ $colorName }}{{ $isColorSoldOut ? ' (sold out)' : '' }}">@if ($colorImage)<img src="{{ $colorImage }}" alt="" loading="lazy" decoding="async">@else{{ $colorName }}@endif</button>
              @endforeach
            </div>
          </fieldset>
          <fieldset class="mb-4">
            <legend class="small fw-semibold mb-2 pdp-option-legend">Size: <span data-selected-size>{{ $defaultVariant->size }}</span></legend>
            <div class="d-flex flex-wrap gap-2 {{ $sizeOptions->count() > 12 ? 'pdp-options-scroll' : '' }}" data-swatch-group="size">
              @foreach ($sizeOptions as $sizeKey => $sizeName)
                @php $isSelectedSize = (string) $sizeKey === $optionKey($defaultVariant->size); @endphp
                <button type="button" class="swatch-option swatch-color swatch-color--label @if ($isSelectedSize) active @endif"
                        data-size-key="{{ $sizeKey }}"
                        data-size-name="{{ $sizeName }}"
                        aria-pressed="{{ $isSelectedSize ? 'true' : 'false' }}"
                        aria-label="Size: {{ $sizeName }}">{{ $sizeName }}</button>
              @endforeach
            </div>
          </fieldset>
        @elseif ($swatchVariants->isNotEmpty())
          <fieldset class="mb-4">
            <legend class="small fw-semibold mb-2 pdp-option-legend">Variant: <span data-selected-color-label>{{ $defaultSelectionLabel }}</span></legend>
            <div class="d-flex flex-wrap gap-2" data-swatch-group="color">
              {{-- Every variant gets its own thumbnail (not deduplicated by
                   color/name) — two variants of the same pattern but a
                   different size/model are still a different photo, so
                   shoppers pick the exact one they want rather than a
                   shared tile. --}}
              @foreach ($swatchVariants as $variant)
                @php
                  // Falls back to another variant's photo of the same
                  // color (or, lacking a color, the same name) when this
                  // exact variant (e.g. a size with no photo of its own)
                  // wasn't given one — only shows as a plain text pill
                  // when no variant of that group has any photo at all.
                  $swatchImage = $variant->image
                      ?? $product->variants->first(fn ($v) => $variantGroup($v) === $variantGroup($variant) && $v->image)?->image;
                  $swatchLabel = $variantLabel($variant);
                @endphp
                @if ($swatchImage)
                  <button type="button" class="swatch-option swatch-color-image @if ($variant->id === $defaultVariant?->id) active @endif"
                          data-variant-id="{{ $variant->id }}"
                          data-variant-name="{{ $variant->option_label }}"
                          aria-pressed="{{ $variant->id === $defaultVariant?->id ? 'true' : 'false' }}"
                          aria-label="Variant: {{ $swatchLabel }}">
                    <img src="{{ $swatchImage }}" alt="{{ $swatchLabel }}" loading="lazy" decoding="async">
                  </button>
                @else
                  <button type="button" class="swatch-option swatch-color swatch-color--label @if ($variant->id === $defaultVariant?->id) active @endif"
                          data-variant-id="{{ $variant->id }}"
                          data-variant-name="{{ $variant->option_label }}"
                          aria-pressed="{{ $variant->id === $defaultVariant?->id ? 'true' : 'false' }}"
                          aria-label="Variant: {{ $swatchLabel }}">{{ $swatchLabel }}</button>
                @endif
              @endforeach
            </div>
          </fieldset>
        @endif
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
          <i class="bi bi-cart3 me-2" aria-hidden="true"></i>Add to Cart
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
  </div>

  <section class="mt-5" aria-labelledby="product-reviews" style="max-width:700px">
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

  @if ($related->isNotEmpty())
    <section class="mt-5" aria-labelledby="related-products">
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
      <div class="product-card__price-current" data-sticky-price>${{ number_format($defaultPrice, 2) }}</div>
    </div>
    <button type="submit" form="addToCartForm" class="btn btn-accent pdp-sticky-bar__submit" data-buy-button @disabled(! $inStock || ! $defaultVariant)>
      <i class="bi bi-cart-plus me-1" aria-hidden="true"></i> <span class="d-none d-sm-inline">Add to </span>Cart
    </button>
  </div>
</div>

{{-- Tapping (or clicking) the main photo opens it full-screen here — the
     desktop hover-zoom above has no equivalent on touch devices, so this is
     how a phone shopper gets a closer look. The page's own viewport meta
     allows pinch-to-zoom (never disabled site-wide), so once this overlay
     covers the screen the browser's native pinch/pan handles the actual
     magnifying — no custom gesture code needed. --}}
<div class="pdp-lightbox" data-pdp-lightbox aria-hidden="true">
  <button type="button" class="pdp-lightbox__close" data-pdp-lightbox-close aria-label="Close image viewer">
    <i class="bi bi-x-lg" aria-hidden="true"></i>
  </button>
  <img src="" alt="" data-pdp-lightbox-img>
</div>

<script>
  (function () {
    var variants = @json($variantOptions);
    var compareAtPrice = @json($product->compare_at_price ? (float) $product->compare_at_price : null);
    var hiddenInput = document.getElementById('selectedVariantId');
    // Add to Cart, Buy Now and the sticky bar's button all submit
    // #addToCartForm via their `form` attribute from outside it.
    var submitButtons = document.querySelectorAll('[data-buy-button]');
    var message = document.querySelector('[data-variant-message]');
    var selectedColorLabel = document.querySelector('[data-selected-color-label]');
    var currentPriceEl = document.querySelector('[data-current-price]');
    var stickyPriceEl = document.querySelector('[data-sticky-price]');
    var comparePriceWrap = document.querySelector('[data-compare-price-wrap]');
    var percentOffEl = document.querySelector('[data-percent-off]');
    var stockStatusEl = document.querySelector('[data-stock-status]');
    if (!hiddenInput) return;

    // Mirrors the two states the badge is initially rendered with
    // server-side, so picking a different swatch doesn't leave the badge
    // stuck on whichever variant was selected on page load.
    function updateStockBadgeForVariant(variant) {
      if (!variant || !stockStatusEl) return;

      stockStatusEl.innerHTML = variant.in_stock
        ? '<span class="text-success small"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> In Stock</span>'
        : '<span class="text-danger small"><i class="bi bi-x-circle-fill" aria-hidden="true"></i> Out of Stock</span>';
    }

    // Keeps the displayed price in sync with whichever variant is selected,
    // falling back to the product's base price for variants without their
    // own override (see $variantOptions above).
    function updatePriceForVariant(variant) {
      if (!variant || !currentPriceEl) return;
      currentPriceEl.innerHTML = '<span class="visually-hidden">Price:</span>$' + variant.price.toFixed(2);
      if (stickyPriceEl) stickyPriceEl.textContent = '$' + variant.price.toFixed(2);

      var isDiscounted = compareAtPrice !== null && compareAtPrice > variant.price;
      if (comparePriceWrap) comparePriceWrap.style.display = isDiscounted ? '' : 'none';
      if (isDiscounted && percentOffEl) {
        percentOffEl.textContent = 'SAVE ' + Math.round((1 - variant.price / compareAtPrice) * 100) + '%';
      }
    }

    // Picking a variant swaps the main photo to that variant's own chosen
    // image (previously it never changed, so choosing "Black" could still
    // show a white product photo) — the image an admin picked for that
    // variant always wins as the main photo.
    function updateGalleryForVariant(variant) {
      if (!variant || !variant.image) return;
      var thumbs = Array.prototype.slice.call(document.querySelectorAll('[data-gallery-thumb]'));
      var match = thumbs.find(function (t) { return t.dataset.image === variant.image; });
      var main = document.querySelector('[data-gallery-main]');

      // The video thumb swaps the main <img> for a <video>; clicking an
      // image thumb swaps it back.
      if (main && main.tagName === 'VIDEO') {
        var imageThumb = match || thumbs.find(function (t) { return t.dataset.type === 'image'; });
        if (imageThumb) imageThumb.click();
        main = document.querySelector('[data-gallery-main]');
      }
      if (!main || main.tagName !== 'IMG') return;
      main.src = variant.image;

      // A variant photo that isn't in the gallery leaves no thumb highlighted.
      thumbs.forEach(function (t) { setActive(t, t === match); });
      if (match) {
        var strip = match.parentElement;
        strip.scrollLeft = match.offsetLeft - (strip.clientWidth - match.offsetWidth) / 2;
      }
    }

    var colorButtons = document.querySelectorAll('[data-color-key]');
    var sizeButtons = document.querySelectorAll('[data-size-key]');
    var selectedColorEl = document.querySelector('[data-selected-color]');
    var selectedSizeEl = document.querySelector('[data-selected-size]');

    function variantByOptions(colorKey, sizeKey) {
      return variants.find(function (v) { return v.color_key === colorKey && v.size_key === sizeKey; });
    }

    function setActive(btn, isActive) {
      btn.classList.toggle('active', isActive);
      btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
    }

    // Separate Color / Size pickers: highlights the chosen pair and disables
    // sizes the chosen color isn't made in. Sold-out sizes stay clickable so
    // the shopper can see which one is out. No-op for the combined grid.
    function updateOptionPickers(variant) {
      if (selectedColorEl) selectedColorEl.textContent = variant.color;
      if (selectedSizeEl) selectedSizeEl.textContent = variant.size;
      colorButtons.forEach(function (btn) { setActive(btn, btn.dataset.colorKey === variant.color_key); });
      sizeButtons.forEach(function (btn) {
        var match = variantByOptions(variant.color_key, btn.dataset.sizeKey);
        var soldOut = !!match && !match.in_stock;
        setActive(btn, btn.dataset.sizeKey === variant.size_key);
        btn.disabled = !match;
        btn.classList.toggle('is-sold-out', soldOut);
        btn.title = match ? '' : 'Not available in ' + variant.color;
        btn.setAttribute('aria-label', 'Size: ' + btn.dataset.sizeName + (soldOut ? ' (sold out)' : ''));
      });
    }

    function selectVariant(variant) {
      if (!variant) return;
      hiddenInput.value = variant.id;
      if (selectedColorLabel) selectedColorLabel.textContent = variant.label || '';
      submitButtons.forEach(function (btn) { btn.disabled = !variant.in_stock; });
      if (message) message.textContent = variant.in_stock ? '' : 'This option is sold out — try another.';
      updateOptionPickers(variant);
      updateGalleryForVariant(variant);
      updatePriceForVariant(variant);
      updateStockBadgeForVariant(variant);
    }

    function variantById(id) {
      return variants.find(function (v) { return v.id === id; });
    }

    document.querySelectorAll('.swatch-option[data-variant-id]').forEach(function (el) {
      el.addEventListener('click', function () {
        selectVariant(variantById(parseInt(el.dataset.variantId, 10)));
      });
    });

    // Changing color keeps the current size when that color has it in stock,
    // otherwise moves to the color's first in-stock size.
    colorButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var current = variantById(parseInt(hiddenInput.value, 10));
        var sameSize = variantByOptions(btn.dataset.colorKey, current ? current.size_key : '');
        var candidates = Array.prototype.map.call(sizeButtons, function (sizeBtn) {
          return variantByOptions(btn.dataset.colorKey, sizeBtn.dataset.sizeKey);
        }).filter(Boolean);
        var firstInStock = candidates.find(function (v) { return v.in_stock; });

        selectVariant(sameSize && sameSize.in_stock ? sameSize : firstInStock || sameSize || candidates[0]);
      });
    });
    sizeButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var current = variantById(parseInt(hiddenInput.value, 10));
        if (current) selectVariant(variantByOptions(current.color_key, btn.dataset.sizeKey));
      });
    });

    // Syncs the main photo and price to the default variant on load, since
    // the gallery otherwise starts on the product's first general photo
    // rather than the specific variant that's actually pre-selected.
    selectVariant(variantById(@json($defaultVariant?->id)));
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
