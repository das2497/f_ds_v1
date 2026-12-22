@php
    $itemCount = (int) $cart->items->sum('quantity');
    $vendorCount = $cart->items->map(fn ($item) => $item->variant->product->source_vendor)->unique()->count();
    $hasUnavailableItems = $cart->items->contains(
        fn ($item) => $item->variant->stock_status === 'out_of_stock' || ! $item->variant->is_active || ! $item->variant->canBeFulfilledWith($item->design_data)
    );
@endphp
<x-store-layout title="Shopping Cart"
    description="Review the items in your cart and continue to secure checkout."
    robots="noindex, follow">

<main class="container py-4 cart-page">

  <nav aria-label="breadcrumb" class="mb-3">
    <ol class="breadcrumb small mb-0">
      <li class="breadcrumb-item"><a href="{{ route('home') }}" class="text-muted-slate text-decoration-none">Home</a></li>
      <li class="breadcrumb-item active">Shopping Cart</li>
    </ol>
  </nav>

  @if (session('status'))
    <div class="alert alert-success">{{ session('status') }}</div>
  @endif
  @if (session('error'))
    <div class="alert alert-danger">{{ session('error') }}</div>
  @endif

  <h1 class="h3 mb-4">Shopping Cart <span id="cartItemCountLabel" class="text-muted-slate fs-5 fw-normal">({{ $itemCount }} {{ Str::plural('item', $itemCount) }})</span></h1>

  <div id="cartHasItems" class="{{ $cart->items->isEmpty() ? 'd-none' : '' }}">
    <div class="row g-4">
      <div class="col-lg-8">

        <div id="shippingSplitBanner" class="alert-shipping-split mb-3" style="{{ $vendorCount > 1 ? '' : 'display:none;' }}">
          <i class="bi bi-box-seam me-1" aria-hidden="true"></i> Your order will be shipped in <strong><span id="shippingSplitCount">{{ $vendorCount }}</span> separate packages</strong> — you'll get tracking for each once they ship.
        </div>

        <div class="card-surface cart-list">
          @foreach ($cart->items as $item)
            @php
                $product = $item->variant->product;
                $isUnavailable = $item->variant->stock_status === 'out_of_stock' || ! $item->variant->is_active || ! $item->variant->canBeFulfilledWith($item->design_data);
                $compareAt = $item->compareAtUnitPrice();
            @endphp
            <div class="cart-item{{ $isUnavailable ? ' cart-item--unavailable' : '' }}"
                 data-cart-item-id="{{ $item->id }}"
                 data-vendor="{{ $product->source_vendor }}"
                 data-variant-id="{{ $item->product_variant_id }}"
                 data-quantity="{{ $item->quantity }}"
                 data-title="{{ $product->title }}"
                 data-restorable="{{ $item->design_data === null && ! $isUnavailable ? '1' : '0' }}"
                 data-update-url="{{ route('cart.update', $item) }}"
                 data-destroy-url="{{ route('cart.destroy', $item) }}">
              <a href="{{ route('products.show', $product) }}" class="cart-item__image" tabindex="-1" aria-hidden="true">
                @if (! empty($product->images[0]))
                  <img src="{{ $product->images[0] }}" alt="" loading="lazy" decoding="async">
                @else
                  <span class="ph-icon-wrap"><i class="bi bi-box-seam"></i></span>
                @endif
              </a>
              <div class="cart-item__body">
                <div class="cart-item__top">
                  <div class="cart-item__info">
                    <a href="{{ route('products.show', $product) }}" class="cart-item__title">{{ $product->title }}</a>
                    @if ($item->variant->option_label && $item->variant->option_label !== 'Default')
                      <div class="cart-item__variant">{{ $item->variant->option_label }}</div>
                    @endif
                    @if ($item->design_data)
                      <div class="cart-item__variant"><i class="bi bi-brush" aria-hidden="true"></i> Your custom design</div>
                    @endif
                    @if ($isUnavailable)
                      <div class="small text-danger fw-semibold mt-1"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> No longer available — please remove to check out</div>
                    @else
                      <div class="cart-item__stock"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> In stock, ready to ship</div>
                    @endif
                  </div>
                  <div class="cart-item__price">
                    <div class="cart-item__line-total">${{ number_format($item->lineTotal(), 2) }}</div>
                    @if ($compareAt)
                      <div class="cart-item__compare"><span class="visually-hidden">Regular price:</span>${{ number_format($compareAt, 2) }}</div>
                    @endif
                    <div class="cart-item__unit-price" style="{{ $item->quantity > 1 ? '' : 'display:none;' }}">${{ number_format($item->unitPrice(), 2) }} each</div>
                  </div>
                </div>
                <div class="cart-item__actions">
                  @unless ($isUnavailable)
                    <form action="{{ route('cart.update', $item) }}" method="POST" class="cart-item__update-form">
                      @csrf @method('PUT')
                      <div class="qty-stepper">
                        <button type="button" class="qty-stepper__btn" data-step="-1" aria-label="Decrease quantity of {{ $product->title }}" @disabled($item->quantity <= 1)>&minus;</button>
                        <input type="number" name="quantity" value="{{ $item->quantity }}" min="1" max="20" aria-label="Quantity of {{ $product->title }}">
                        <button type="button" class="qty-stepper__btn" data-step="1" aria-label="Increase quantity of {{ $product->title }}" @disabled($item->quantity >= 20)>+</button>
                      </div>
                      <noscript><button type="submit" class="btn btn-sm btn-outline-secondary">Update</button></noscript>
                    </form>
                  @endunless
                  <div class="cart-item__links">
                    @auth
                      @unless ($item->design_data)
                        <form action="{{ route('wishlist.store') }}" method="POST" class="cart-item__save-form">
                          @csrf
                          <input type="hidden" name="product_id" value="{{ $product->id }}">
                          <button type="submit" class="cart-item__link"><i class="bi bi-heart" aria-hidden="true"></i> Save for later</button>
                        </form>
                      @endunless
                    @endauth
                    <form action="{{ route('cart.destroy', $item) }}" method="POST" class="cart-item__remove-form">
                      @csrf @method('DELETE')
                      <button type="submit" class="cart-item__link cart-item__link--danger"><i class="bi bi-trash3" aria-hidden="true"></i> Remove<span class="visually-hidden"> {{ $product->title }}</span></button>
                    </form>
                  </div>
                </div>
              </div>
            </div>
          @endforeach
        </div>

        <a href="{{ route('products.index') }}" class="cart-continue"><i class="bi bi-arrow-left" aria-hidden="true"></i> Continue shopping</a>
      </div>

      <div class="col-lg-4">
        <div class="cart-summary" id="cartSummary">
          <h2 class="h5 mb-3">Order Summary</h2>

          <div class="row-line"><span class="text-muted-slate">Subtotal (<span id="cartSummaryCount">{{ $itemCount }} {{ Str::plural('item', $itemCount) }}</span>)</span><span id="cartSubtotal">${{ number_format($subtotal, 2) }}</span></div>
          <div class="row-line text-success fw-semibold" id="cartSavingsRow" style="{{ $savings > 0 ? '' : 'display:none;' }}"><span>You save</span><span>&minus;$<span id="cartSavings">{{ number_format($savings, 2) }}</span></span></div>
          <div class="row-line"><span class="text-muted-slate">Shipping</span><span class="text-muted-slate">Calculated at checkout</span></div>
          <div class="row-line"><span class="text-muted-slate">Estimated tax</span><span class="text-muted-slate">Calculated at checkout</span></div>
          <div class="row-line total"><span>Estimated total</span><span id="cartEstimatedTotal">${{ number_format($subtotal, 2) }}</span></div>

          <div id="checkoutWarning" class="alert-cart-warning mb-3" style="{{ $hasUnavailableItems ? '' : 'display:none;' }}">
            <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i> Remove unavailable items before checking out.
          </div>
          <button type="button" id="checkoutDisabledBtn" class="btn btn-accent w-100" style="{{ $hasUnavailableItems ? '' : 'display:none;' }}" disabled>Proceed to Checkout <i class="bi bi-arrow-right"></i></button>
          <a href="{{ route('checkout.show') }}" id="checkoutLink" class="btn btn-accent w-100" style="{{ $hasUnavailableItems ? 'display:none;' : '' }}">Proceed to Checkout <i class="bi bi-arrow-right"></i></a>

          <x-payment-icons class="d-flex justify-content-center flex-wrap mt-3" />

          <ul class="cart-trust list-unstyled mb-0">
            <li><i class="bi bi-shield-lock" aria-hidden="true"></i> Secure checkout via Stripe</li>
            <li><i class="bi bi-truck" aria-hidden="true"></i> Tracking for every package</li>
            <li><i class="bi bi-headset" aria-hidden="true"></i> Questions? <a href="{{ route('contact') }}">Contact support</a></li>
          </ul>
        </div>
      </div>
    </div>

    {{-- Phones: the summary sits below every item, so the total and the
         checkout button stay reachable at the bottom of the screen. --}}
    <div class="cart-mobile-bar d-lg-none" id="cartMobileBar">
      <div>
        <div class="small text-muted-slate">Estimated total</div>
        <div class="fw-bold fs-5" id="cartMobileTotal">${{ number_format($subtotal, 2) }}</div>
      </div>
      <a href="{{ route('checkout.show') }}" class="btn btn-accent" id="cartMobileCheckout" @if ($hasUnavailableItems) aria-disabled="true" tabindex="-1" @endif>Checkout <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div>
  </div>

  <div id="cartEmptyState" class="card-surface cart-empty {{ $cart->items->isEmpty() ? '' : 'd-none' }}">
    <span class="cart-empty__icon" aria-hidden="true"><i class="bi bi-bag"></i></span>
    <h2 class="h4 mb-2">Your bag is empty</h2>
    <p class="text-muted-slate mb-4">Looks like you haven't added anything yet. Explore our stores to find something you'll love.</p>
    <div class="d-flex flex-wrap justify-content-center gap-2">
      <a href="{{ route('products.index') }}" class="btn btn-accent">Start shopping</a>
      <a href="{{ route('products.index', ['deals' => 1]) }}" class="btn btn-outline-secondary">Browse deals</a>
    </div>
  </div>

  @if ($recommendedProducts->isNotEmpty())
    <section class="mt-5" aria-labelledby="cartRecommendations">
      <h2 id="cartRecommendations" class="h4 mb-3">You might also like</h2>
      <div class="cart-recommendations">
        @foreach ($recommendedProducts as $product)
          <x-product-card :product="$product" />
        @endforeach
      </div>
    </section>
  @endif

  <div class="cart-toast" id="cartToast" role="status" aria-live="polite" hidden>
    <span id="cartToastText"></span>
    <button type="button" class="cart-toast__undo" id="cartToastUndo" hidden>Undo</button>
  </div>

  {{-- Undo re-adds a removed line through the normal add-to-cart form. --}}
  <form action="{{ route('cart.store') }}" method="POST" id="cartRestoreForm" class="d-none">
    @csrf
    <input type="hidden" name="product_variant_id" value="">
    <input type="hidden" name="quantity" value="">
  </form>
</main>

<script>
  (function () {
    var csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    var toast = document.getElementById('cartToast');
    var toastText = document.getElementById('cartToastText');
    var toastUndo = document.getElementById('cartToastUndo');
    var toastTimer = null;

    function itemsLabel(count) {
      return count + ' item' + (count === 1 ? '' : 's');
    }

    function setText(id, text) {
      var el = document.getElementById(id);
      if (el) el.textContent = text;
    }

    function updateCartBadge(count) {
      var badge = document.querySelector('[data-cart-badge]');
      if (badge) badge.textContent = count;
      var link = document.querySelector('[data-cart-link]');
      if (link) link.setAttribute('aria-label', 'Bag (' + count + ' items)');
    }

    function toggleCheckoutState(hasUnavailable) {
      var warning = document.getElementById('checkoutWarning');
      var disabledBtn = document.getElementById('checkoutDisabledBtn');
      var link = document.getElementById('checkoutLink');
      var mobile = document.getElementById('cartMobileCheckout');
      if (warning && disabledBtn && link) {
        warning.style.display = hasUnavailable ? '' : 'none';
        disabledBtn.style.display = hasUnavailable ? '' : 'none';
        link.style.display = hasUnavailable ? 'none' : '';
      }
      if (mobile) {
        if (hasUnavailable) {
          mobile.setAttribute('aria-disabled', 'true');
          mobile.setAttribute('tabindex', '-1');
        } else {
          mobile.removeAttribute('aria-disabled');
          mobile.removeAttribute('tabindex');
        }
      }
    }

    function recomputeShippingSplit() {
      var banner = document.getElementById('shippingSplitBanner');
      if (! banner) return;
      var vendors = {};
      document.querySelectorAll('.cart-item[data-vendor]').forEach(function (el) {
        vendors[el.dataset.vendor] = true;
      });
      var count = Object.keys(vendors).length;
      setText('shippingSplitCount', count);
      banner.style.display = count > 1 ? '' : 'none';
    }

    function showEmptyStateIfNeeded(cartCount) {
      if (cartCount > 0) return;
      var hasItems = document.getElementById('cartHasItems');
      var empty = document.getElementById('cartEmptyState');
      if (hasItems) hasItems.classList.add('d-none');
      if (empty) empty.classList.remove('d-none');
    }

    function applySummary(data) {
      setText('cartSubtotal', '$' + data.subtotal);
      setText('cartEstimatedTotal', '$' + data.subtotal);
      setText('cartMobileTotal', '$' + data.subtotal);
      setText('cartSavings', data.savings);
      var savingsRow = document.getElementById('cartSavingsRow');
      if (savingsRow) savingsRow.style.display = parseFloat(String(data.savings).replace(/,/g, '')) > 0 ? '' : 'none';
      setText('cartItemCountLabel', '(' + itemsLabel(data.cart_count) + ')');
      setText('cartSummaryCount', itemsLabel(data.cart_count));
      updateCartBadge(data.cart_count);
      toggleCheckoutState(data.has_unavailable_items);
      showEmptyStateIfNeeded(data.cart_count);
    }

    function showToast(message, undo) {
      if (! toast) return;
      clearTimeout(toastTimer);
      toastText.textContent = message;
      toastUndo.hidden = ! undo;
      toastUndo.onclick = undo || null;
      toast.hidden = false;
      toastTimer = setTimeout(function () { toast.hidden = true; }, 8000);
    }

    function showError(message) {
      showToast(message || 'Something went wrong. Please try again.');
    }

    function restoreItem(variantId, quantity) {
      var form = document.getElementById('cartRestoreForm');
      if (! form) return;
      form.querySelector('[name="product_variant_id"]').value = variantId;
      form.querySelector('[name="quantity"]').value = quantity;
      form.submit();
    }

    function removeRow(row, message) {
      return fetch(row.dataset.destroyUrl, {
        method: 'DELETE',
        headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken},
      })
        .then(function (res) {
          if (! res.ok) throw new Error('Request failed');

          return res.json();
        })
        .then(function (data) {
          var variantId = row.dataset.variantId;
          var quantity = row.dataset.quantity;
          var restorable = row.dataset.restorable === '1';
          row.remove();
          applySummary(data);
          recomputeShippingSplit();
          showToast(message, restorable ? function () { restoreItem(variantId, quantity); } : null);
        });
    }

    document.querySelectorAll('.cart-item').forEach(function (row) {
      var lineTotalEl = row.querySelector('.cart-item__line-total');
      var unitPriceEl = row.querySelector('.cart-item__unit-price');
      var stepper = row.querySelector('.qty-stepper');
      var pending = null;

      function syncStepperButtons(input) {
        var value = parseInt(input.value || '1', 10);
        stepper.querySelector('[data-step="-1"]').disabled = value <= parseInt(input.min || '1', 10);
        stepper.querySelector('[data-step="1"]').disabled = value >= parseInt(input.max || '20', 10);
      }

      function submitQuantity(input) {
        var min = parseInt(input.min || '1', 10);
        var max = parseInt(input.max || '20', 10);
        var value = Math.min(max, Math.max(min, parseInt(input.value || '1', 10) || min));
        input.value = value;
        syncStepperButtons(input);
        row.classList.add('is-syncing');

        // Rapid +/- clicks only send the last quantity.
        clearTimeout(pending);
        pending = setTimeout(function () {
          fetch(row.dataset.updateUrl, {
            method: 'PUT',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({quantity: value}),
          })
            .then(function (res) {
              if (! res.ok) throw new Error('Request failed');

              return res.json();
            })
            .then(function (data) {
              row.dataset.quantity = data.item.quantity;
              if (lineTotalEl) lineTotalEl.textContent = '$' + data.item.line_total;
              if (unitPriceEl) {
                unitPriceEl.textContent = '$' + data.item.unit_price + ' each';
                unitPriceEl.style.display = data.item.quantity > 1 ? '' : 'none';
              }
              applySummary(data);
            })
            .catch(function () {
              input.value = row.dataset.quantity;
              syncStepperButtons(input);
              showError('Could not update quantity. Please try again.');
            })
            .finally(function () {
              row.classList.remove('is-syncing');
            });
        }, 300);
      }

      if (stepper) {
        var input = stepper.querySelector('input[name="quantity"]');
        if (input) {
          stepper.querySelectorAll('button[data-step]').forEach(function (btn) {
            btn.addEventListener('click', function () {
              input.value = parseInt(input.value || '1', 10) + parseInt(btn.dataset.step, 10);
              submitQuantity(input);
            });
          });
          input.addEventListener('change', function () {
            submitQuantity(input);
          });
        }
      }

      var removeForm = row.querySelector('.cart-item__remove-form');
      if (removeForm) {
        removeForm.addEventListener('submit', function (e) {
          e.preventDefault();
          row.classList.add('is-updating');
          removeRow(row, row.dataset.title + ' was removed from your bag.').catch(function () {
            row.classList.remove('is-updating');
            showError('Could not remove item. Please try again.');
          });
        });
      }

      // Save for later: add to the wishlist, then take the line out of the cart.
      var saveForm = row.querySelector('.cart-item__save-form');
      if (saveForm) {
        saveForm.addEventListener('submit', function (e) {
          e.preventDefault();
          row.classList.add('is-updating');
          fetch(saveForm.action, {
            method: 'POST',
            headers: {'X-CSRF-TOKEN': csrfToken},
            body: new FormData(saveForm),
          })
            .then(function (res) {
              if (! res.ok) throw new Error('Request failed');

              return removeRow(row, row.dataset.title + ' was saved to your Saved items.');
            })
            .catch(function () {
              row.classList.remove('is-updating');
              showError('Could not save this item. Please try again.');
            });
        });
      }
    });

    var mobileCheckout = document.getElementById('cartMobileCheckout');
    if (mobileCheckout) {
      mobileCheckout.addEventListener('click', function (e) {
        if (mobileCheckout.getAttribute('aria-disabled') === 'true') {
          e.preventDefault();
          showError('Remove unavailable items before checking out.');
        }
      });
    }
  })();
</script>

</x-store-layout>
