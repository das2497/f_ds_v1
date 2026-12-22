@php
    $activeCategory = request('cat');
    $onProducts = request()->routeIs('products.index');
    $onDeals = $onProducts && request()->boolean('deals');
    $onNewArrivals = $onProducts && ! $activeCategory && ! $onDeals && request('sort') === 'newest';
    $onTrending = $onProducts && ! $activeCategory && ! $onDeals && request('sort') === 'trending';
    $onCustomPrints = request()->routeIs('custom-prints.*');
@endphp
<nav class="mega-nav d-none d-lg-block" aria-label="Store navigation">
  <div class="container">
    <ul class="mega-nav__list">
      <li class="mega-nav__stores" data-stores-menu>
        <button type="button" class="mega-nav__stores-toggle @if ($activeCategory) active @endif" aria-expanded="false" aria-controls="megaNavStoresPanel">
          <i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> All stores <i class="bi bi-chevron-down" aria-hidden="true"></i>
        </button>
        <div class="mega-nav__more-panel" id="megaNavStoresPanel">
          @foreach ($navCategories as $category)
            <div class="mega-nav__more-group">
              <a href="{{ route('products.index', ['cat' => $category->slug]) }}" class="mega-nav__more-title" @if ($activeCategory === $category->slug) aria-current="page" @endif>{{ $category->name }}</a>
              @foreach ($category->subcategories as $subcategory)
                <a href="{{ route('products.index', ['cat' => $category->slug, 'sub' => $subcategory->slug]) }}" class="mega-nav__sub-link">{{ $subcategory->name }}</a>
              @endforeach
            </div>
          @endforeach
          <a href="{{ route('products.index') }}" class="mega-nav__stores-all">Shop all products <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </div>
      </li>
      <li class="mega-nav__item"><a href="{{ route('home') }}" class="mega-nav__link @if (request()->routeIs('home')) active @endif" @if (request()->routeIs('home')) aria-current="page" @endif>Home</a></li>
      <li class="mega-nav__item"><a href="{{ route('products.index', ['sort' => 'newest']) }}" class="mega-nav__link @if ($onNewArrivals) active @endif" @if ($onNewArrivals) aria-current="page" @endif>New arrivals</a></li>
      <li class="mega-nav__item"><a href="{{ route('products.index', ['sort' => 'trending']) }}" class="mega-nav__link @if ($onTrending) active @endif" @if ($onTrending) aria-current="page" @endif>Trending</a></li>
      <li class="mega-nav__item"><a href="{{ route('custom-prints.index') }}" class="mega-nav__link @if ($onCustomPrints) active @endif" @if ($onCustomPrints) aria-current="page" @endif>Custom prints</a></li>
      <li class="mega-nav__item"><a href="{{ route('products.index', ['deals' => 1]) }}" class="mega-nav__link mega-nav__link--deals @if ($onDeals) active @endif" @if ($onDeals) aria-current="page" @endif>Deals</a></li>
      <li class="mega-nav__item mega-nav__item--end"><a href="{{ route('contact') }}" class="mega-nav__link mega-nav__link--muted @if (request()->routeIs('contact')) active @endif" @if (request()->routeIs('contact')) aria-current="page" @endif>Help &amp; support</a></li>
    </ul>
  </div>
</nav>
