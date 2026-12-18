@php
    $inStock = $product->variants->contains(fn ($v) => $v->stock_status !== 'out_of_stock');
    $defaultVariant = $product->variants->first(fn ($v) => $v->stock_status !== 'out_of_stock') ?? $product->variants->first();
    $defaultVariantInStock = ($defaultVariant?->stock_status ?? 'out_of_stock') !== 'out_of_stock';

    // Printful variants vary by color and size independently, so a flat grid
    // of every combination (seen on real products: 50+ swatches) overwhelms
    // the picker. Grouping by color first, with sizes as a second-step pill
    // row (built client-side — see the script below), keeps the first choice
    // to a handful of visually distinct options.
    $variantGroup = fn ($v) => $v->color ?: $v->option_label;
    $variantSizeLabel = fn ($v) => $v->size ?: $v->option_label;
    $defaultColorKey = $defaultVariant ? (string) $variantGroup($defaultVariant) : null;

    // Sizes sort in real garment order (S, M, L, XL, ...) rather than
    // alphabetically (which would put "L" before "S") — this only mattered
    // once sizes became their own visible pill row below; an unlisted size
    // name still sorts after every known one, alphabetically among itself.
    $sizeRank = ['xs' => 0, 's' => 1, 'm' => 2, 'l' => 3, 'xl' => 4, 'xxl' => 5, '2xl' => 5, 'xxxl' => 6, '3xl' => 6];
    $sizeSortKey = fn ($v) => [$sizeRank[strtolower(trim((string) $variantSizeLabel($v)))] ?? 99, $variantSizeLabel($v)];

    $colorOptions = $product->variants
        ->sortBy(fn ($v) => [$variantGroup($v), ...$sizeSortKey($v)])
        ->groupBy($variantGroup)
        ->map(fn ($variants, $colorKey) => [
            'key' => (string) $colorKey,
            'label' => (string) $colorKey,
            'image' => $variants->first(fn ($v) => $v->image)?->image,
            'variants' => $variants->sortBy($sizeSortKey)->map(fn ($v) => [
                'id' => $v->id,
                'size_label' => $variantSizeLabel($v),
                'in_stock' => $v->stock_status !== 'out_of_stock',
                'price' => (float) ($v->price ?? $product->price),
                // Falls back to a same-color sibling's photo (or the
                // group's own thumbnail) for a size with no photo of its
                // own, same fallback rule product-detail.blade.php uses.
                'image' => $v->image ?? $variants->first(fn ($sibling) => $sibling->image)?->image,
            ])->values(),
        ])
        ->values();

    $defaultPrice = (float) ($defaultVariant?->price ?? $product->price);
    $images = collect($product->images ?? [])->filter()->values();
    $defaultReferenceImage = $defaultVariant?->image ?? $images->first();

    $crumbs = [['name' => 'Home', 'url' => route('home')], ['name' => 'Custom Prints', 'url' => route('custom-prints.index')]];
@endphp
<x-store-layout
    :title="$product->title.' — Custom Print'"
    :description="'Design your own '.$product->title.' at '.config('store.name').'.'"
    :canonical="route('custom-prints.show', $product)">

<main class="container py-4">

  @error('product_variant_id')
    <div class="alert alert-danger">{{ $message }}</div>
  @enderror

  <nav aria-label="Breadcrumb" class="mb-4">
    <ol class="breadcrumb small mb-0">
      @foreach ($crumbs as $crumb)
        <li class="breadcrumb-item"><a href="{{ $crumb['url'] }}" class="text-muted-slate text-decoration-none">{{ $crumb['name'] }}</a></li>
      @endforeach
      <li class="breadcrumb-item active" aria-current="page">{{ $product->title }}</li>
    </ol>
  </nav>

  <div class="row g-5">
    <div class="col-lg-6">
      <div class="pdp-gallery">
        <div class="pdp-gallery-main" data-gallery-zoom>
          @if ($images->isNotEmpty())
            <img src="{{ $images->first() }}" alt="{{ $product->title }}" data-gallery-main decoding="async">
          @else
            <div class="ph-icon-wrap" style="width:100%;height:100%" role="img" aria-label="No image available for {{ $product->title }}" data-gallery-main>
              <i class="bi bi-box-seam" aria-hidden="true"></i>
            </div>
          @endif
        </div>
      </div>
    </div>

    <div class="col-lg-6">
      <span class="badge-new mb-2"><i class="bi bi-brush"></i> Custom Print</span>
      <h1 class="h3 mb-2">{{ $product->title }}</h1>

      <div class="d-flex align-items-center gap-2 mb-3" data-stock-status aria-live="polite">
        @if ($defaultVariantInStock)
          <span class="text-success small"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> In Stock</span>
        @else
          <span class="text-danger small"><i class="bi bi-x-circle-fill" aria-hidden="true"></i> Out of Stock</span>
        @endif
      </div>

      <div class="mb-4" data-price-wrap>
        <span class="product-card__price-current fs-2" data-current-price>
          <span class="visually-hidden">Price:</span>${{ number_format($defaultPrice, 2) }}
        </span>
      </div>

      <form action="{{ route('cart.store') }}" method="POST" id="addToCartForm">
        @csrf
        <input type="hidden" name="product_variant_id" id="selectedVariantId" value="{{ $defaultVariant?->id }}">
        <input type="hidden" name="design_data" id="designDataInput" value="">

        @if ($colorOptions->isNotEmpty())
          <fieldset class="mb-3">
            <legend class="small fw-semibold mb-2 pdp-option-legend">Color: <span data-selected-color-label>{{ $defaultColorKey }}</span></legend>
            <div class="d-flex flex-wrap gap-2" data-swatch-group="color">
              @foreach ($colorOptions as $color)
                @if ($color['image'])
                  <button type="button" class="swatch-option swatch-color-image @if ($color['key'] === $defaultColorKey) active @endif"
                          data-color-key="{{ $color['key'] }}"
                          aria-pressed="{{ $color['key'] === $defaultColorKey ? 'true' : 'false' }}"
                          aria-label="Color: {{ $color['label'] }}">
                    <img src="{{ $color['image'] }}" alt="{{ $color['label'] }}" loading="lazy" decoding="async">
                  </button>
                @else
                  <button type="button" class="swatch-option swatch-color swatch-color--label @if ($color['key'] === $defaultColorKey) active @endif"
                          data-color-key="{{ $color['key'] }}"
                          aria-pressed="{{ $color['key'] === $defaultColorKey ? 'true' : 'false' }}"
                          aria-label="Color: {{ $color['label'] }}">{{ $color['label'] }}</button>
                @endif
              @endforeach
            </div>
          </fieldset>

          {{-- Hidden/populated by the script below — a color with only one
               size would otherwise show one redundant pill repeating the
               color choice. --}}
          <fieldset class="mb-4" data-size-fieldset style="display:none">
            <legend class="small fw-semibold mb-2 pdp-option-legend">Size: <span data-selected-size-label></span></legend>
            <div class="d-flex flex-wrap gap-2" data-swatch-group="size"></div>
          </fieldset>
        @endif

        @include('store._customer-design-canvas', ['placements' => $placements, 'referenceImage' => $defaultReferenceImage, 'mockup' => $mockup ?? ['templates' => [], 'variants' => []]])

        <div class="d-flex align-items-center gap-3 mb-3 flex-wrap pdp-cart-actions">
          <div class="qty-stepper" data-qty-wrap>
            <button type="button" data-action="qty-decrease" aria-label="Decrease quantity">&minus;</button>
            <label for="qtyInput" class="visually-hidden">Quantity</label>
            <input type="text" id="qtyInput" value="1" name="quantity" inputmode="numeric" autocomplete="off" pattern="[0-9]*" data-qty-input>
            <button type="button" data-action="qty-increase" aria-label="Increase quantity">+</button>
          </div>
          <button type="submit" class="btn btn-accent flex-grow-1" @disabled(! $inStock || ! $defaultVariant)>
            <i class="bi bi-cart-plus me-1" aria-hidden="true"></i> Add to Cart
          </button>
        </div>
      </form>

      @if ($product->description)
        <div class="vendor-description rich-content text-muted-slate mt-3">{!! $product->description !!}</div>
      @endif
    </div>
  </div>
</main>

<script>
  (function () {
    var colorOptions = @json($colorOptions);
    var hiddenInput = document.getElementById('selectedVariantId');
    var currentPriceEl = document.querySelector('[data-current-price]');
    var stockStatusEl = document.querySelector('[data-stock-status]');
    var selectedColorLabel = document.querySelector('[data-selected-color-label]');
    var selectedSizeLabel = document.querySelector('[data-selected-size-label]');
    var sizeFieldset = document.querySelector('[data-size-fieldset]');
    var sizeGroup = document.querySelector('[data-swatch-group="size"]');
    var colorButtons = document.querySelectorAll('[data-swatch-group="color"] .swatch-option');
    var submitBtn = document.querySelector('button[form="addToCartForm"][type="submit"], #addToCartForm button[type="submit"]');
    // Swapped to the selected color's photo so the design canvas's backdrop
    // always matches the variant the shopper is about to order, not
    // whichever one happened to load first.
    if (!hiddenInput) return;

    function updateStockBadge(inStock) {
      if (!stockStatusEl) return;
      stockStatusEl.innerHTML = inStock
        ? '<span class="text-success small"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> In Stock</span>'
        : '<span class="text-danger small"><i class="bi bi-x-circle-fill" aria-hidden="true"></i> Out of Stock</span>';
    }

    function updatePrice(price) {
      if (!currentPriceEl) return;
      currentPriceEl.innerHTML = '<span class="visually-hidden">Price:</span>$' + price.toFixed(2);
    }

    function updateReferenceImage(url) {
      if (!url) return;
      // Re-queried each time: the design studio builds its own copy of the
      // photo lazily, the first time the shopper opens it.
      document.querySelectorAll('.js-design-reference').forEach(function (img) { img.src = url; });
      document.querySelectorAll('.js-design-studio').forEach(function (el) { el.dataset.referenceImage = url; });
    }

    function colorByKey(key) {
      return colorOptions.find(function (c) { return c.key === key; });
    }

    function selectVariant(color, variant) {
      hiddenInput.value = variant.id;
      document.dispatchEvent(new CustomEvent('custom-print:variant-selected', { detail: { variantId: variant.id } }));
      if (selectedColorLabel) selectedColorLabel.textContent = color.label;
      if (selectedSizeLabel) selectedSizeLabel.textContent = variant.size_label;
      updatePrice(variant.price);
      updateStockBadge(variant.in_stock);
      updateReferenceImage(variant.image || color.image);
      if (submitBtn) submitBtn.disabled = !variant.in_stock;

      sizeGroup.querySelectorAll('.js-size-pill').forEach(function (pill) {
        var active = parseInt(pill.dataset.variantId, 10) === variant.id;
        pill.classList.toggle('active', active);
        pill.setAttribute('aria-pressed', active ? 'true' : 'false');
      });
    }

    // Rebuilds the size-pill row for the chosen color and returns the
    // variant that ends up selected (the previously selected size if this
    // color still has it, else its first in-stock size).
    function renderSizePills(color, preselectVariantId) {
      sizeGroup.innerHTML = '';

      if (color.variants.length <= 1) {
        sizeFieldset.style.display = 'none';
        return color.variants[0];
      }

      sizeFieldset.style.display = '';
      var toSelect = color.variants.find(function (v) { return v.id === preselectVariantId; })
        || color.variants.find(function (v) { return v.in_stock; })
        || color.variants[0];

      color.variants.forEach(function (variant) {
        var pill = document.createElement('button');
        pill.type = 'button';
        pill.className = 'swatch-option swatch-color swatch-color--label js-size-pill' + (variant.id === toSelect.id ? ' active' : '');
        pill.dataset.variantId = variant.id;
        pill.setAttribute('aria-pressed', variant.id === toSelect.id ? 'true' : 'false');
        pill.setAttribute('aria-label', 'Size: ' + variant.size_label + (variant.in_stock ? '' : ' (out of stock)'));
        pill.textContent = variant.size_label;
        pill.addEventListener('click', function () { selectVariant(color, variant); });
        sizeGroup.appendChild(pill);
      });

      return toSelect;
    }

    function selectColor(colorKey, preselectVariantId) {
      var color = colorByKey(colorKey);
      if (!color) return;

      colorButtons.forEach(function (btn) {
        var active = btn.dataset.colorKey === colorKey;
        btn.classList.toggle('active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      });

      selectVariant(color, renderSizePills(color, preselectVariantId));
    }

    colorButtons.forEach(function (button) {
      button.addEventListener('click', function () { selectColor(button.dataset.colorKey, null); });
    });

    if (colorOptions.length) {
      selectColor(@json($defaultColorKey), @json($defaultVariant?->id));
    }
  })();
</script>

</x-store-layout>
