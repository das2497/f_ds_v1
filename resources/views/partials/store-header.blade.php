@php
    $activeCategory = request('cat');
    $freeShippingThreshold = config('store.free_shipping_threshold');
@endphp

<div class="site-topbar py-2">
  <div class="container d-flex justify-content-between align-items-center">
    <div>Free US shipping on orders over ${{ $freeShippingThreshold }}</div>
    <div class="d-none d-md-block">United States &middot; USD</div>
  </div>
</div>

<header class="site-header py-3">
  <div class="container">
    <div class="row align-items-center g-3">
      <div class="col-auto">
        <a class="navbar-brand" href="{{ route('home') }}" aria-label="{{ config('store.name') }} — back to home">
          <img src="{{ asset('images/logo.jpeg') }}" alt="{{ config('store.name') }}" width="144" height="40">
        </a>
      </div>

      <div class="col col-lg-auto order-lg-3 site-actions">
        @auth
          @if (auth()->user()->hasAnyRole(['admin', 'super-admin']))
            <a href="{{ route('admin.dashboard') }}" class="site-action" aria-label="Admin panel">
              <i class="bi bi-speedometer2" aria-hidden="true"></i>
              <span class="site-action__label">Admin</span>
            </a>
          @endif
        @endauth

        <a href="{{ auth()->check() ? route('account.dashboard') : route('login') }}" class="site-action"
           aria-label="{{ auth()->check() ? 'Account' : 'Sign in to your account' }}">
          <i class="bi bi-person" aria-hidden="true"></i>
          <span class="site-action__label">Account</span>
        </a>

        <a href="{{ auth()->check() ? route('wishlist.index') : route('login') }}" class="site-action"
           aria-label="Saved items{{ $wishlistItemCount > 0 ? " ({$wishlistItemCount} items)" : ' (empty)' }}">
          <i class="bi bi-heart" aria-hidden="true"></i>
          @if ($wishlistItemCount > 0)
            <span class="cart-badge" aria-hidden="true">{{ $wishlistItemCount }}</span>
          @endif
          <span class="site-action__label">Saved</span>
        </a>

        <a href="{{ route('cart.index') }}" class="site-action" data-cart-link
           aria-label="Bag ({{ $cartItemCount }} items)">
          <i class="bi bi-bag" aria-hidden="true"></i>
          <span class="cart-badge" data-cart-badge aria-hidden="true">{{ $cartItemCount }}</span>
          <span class="site-action__label">Bag</span>
        </a>
      </div>

      <div class="col-12 col-lg order-lg-2">
        <form class="site-search d-flex" role="search" action="{{ route('products.index') }}" method="GET"
              data-search-suggest="{{ route('search.suggestions') }}">
          <label for="siteSearchStore" class="visually-hidden">Search in store</label>
          <select name="cat" id="siteSearchStore" class="site-search__store d-none d-md-block">
            <option value="">All stores</option>
            @foreach ($navCategories as $category)
              <option value="{{ $category->slug }}" @selected($activeCategory === $category->slug)>{{ $category->name }}</option>
            @endforeach
          </select>
          <label for="siteSearchInput" class="visually-hidden">Search products</label>
          <input type="search" name="q" id="siteSearchInput" class="form-control"
                 value="{{ request('q') }}" placeholder="Search products, stores and more"
                 autocomplete="off" enterkeyhint="search" role="combobox"
                 aria-autocomplete="list" aria-expanded="false" aria-controls="siteSearchResults">
          <button class="btn" type="submit" aria-label="Search">
            <i class="bi bi-search" aria-hidden="true"></i>
          </button>
          <div class="search-suggest d-none" data-search-panel>
            <div class="search-suggest__note d-none" role="status" data-search-note></div>
            <div id="siteSearchResults" role="listbox" aria-label="Search suggestions"></div>
            <button type="submit" class="search-suggest__all" data-search-all></button>
          </div>
        </form>
      </div>
    </div>

    <nav class="category-chip-row mt-3 d-lg-none" aria-label="Product categories">
      <a href="{{ route('products.index') }}"
         class="category-chip @if (request()->routeIs('products.index') && ! $activeCategory) active @endif"
         @if (request()->routeIs('products.index') && ! $activeCategory) aria-current="page" @endif>All Products</a>
      @foreach ($navCategories as $category)
        <a href="{{ route('products.index', ['cat' => $category->slug]) }}"
           class="category-chip @if ($activeCategory === $category->slug) active @endif"
           @if ($activeCategory === $category->slug) aria-current="page" @endif>{{ $category->name }}</a>
      @endforeach
      <a href="{{ route('products.index', ['deals' => 1]) }}"
         class="category-chip @if (request()->boolean('deals')) active @endif">Deals</a>
    </nav>
  </div>
</header>
