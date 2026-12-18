@php
    $activeCategory = request('cat');
    $onProducts = request()->routeIs('products.index');
    $onDeals = $onProducts && request()->boolean('deals');
    $onAllProducts = $onProducts && ! $activeCategory && ! $onDeals;
    $onCustomPrints = request()->routeIs('custom-prints.*');
@endphp
{{-- Categories that don't fit on one line are moved into "More" by main.js. --}}
<nav class="mega-nav d-none d-lg-block" aria-label="Product categories">
  <div class="container">
    <ul class="mega-nav__list" data-priority-nav>
      <li class="mega-nav__item"><a href="{{ route('products.index') }}" class="mega-nav__link @if ($onAllProducts) active @endif" @if ($onAllProducts) aria-current="page" @endif>All Products</a></li>
      <li class="mega-nav__item"><a href="{{ route('custom-prints.index') }}" class="mega-nav__link @if ($onCustomPrints) active @endif" @if ($onCustomPrints) aria-current="page" @endif>Custom Prints</a></li>
      @foreach ($navCategories as $category)
        <li class="mega-nav__item" data-nav-category="{{ $category->slug }}">
          <a href="{{ route('products.index', ['cat' => $category->slug]) }}" class="mega-nav__link @if ($activeCategory === $category->slug) active @endif" @if ($activeCategory === $category->slug) aria-current="page" @endif>
            {{ $category->name }}@if ($category->subcategories->isNotEmpty()) <i class="bi bi-chevron-down" aria-hidden="true"></i>@endif
          </a>
          @if ($category->subcategories->isNotEmpty())
            <div class="mega-nav__panel">
              <div class="mega-nav__panel-inner">
                <div class="mega-nav__sublist">
                  <div class="mega-nav__sub-title">Shop {{ $category->name }}</div>
                  @foreach ($category->subcategories as $subcategory)
                    <a href="{{ route('products.index', ['cat' => $category->slug, 'sub' => $subcategory->slug]) }}" class="mega-nav__sub-link">{{ $subcategory->name }}</a>
                  @endforeach
                </div>
              </div>
            </div>
          @endif
        </li>
      @endforeach
      <li class="mega-nav__more d-none" data-nav-more>
        <button type="button" class="mega-nav__link" aria-expanded="false" aria-controls="megaNavMorePanel">
          More <i class="bi bi-chevron-down" aria-hidden="true"></i>
        </button>
        <div class="mega-nav__more-panel" id="megaNavMorePanel">
          @foreach ($navCategories as $category)
            <div class="mega-nav__more-group" data-nav-more-category="{{ $category->slug }}">
              <a href="{{ route('products.index', ['cat' => $category->slug]) }}" class="mega-nav__more-title" @if ($activeCategory === $category->slug) aria-current="page" @endif>{{ $category->name }}</a>
              @foreach ($category->subcategories as $subcategory)
                <a href="{{ route('products.index', ['cat' => $category->slug, 'sub' => $subcategory->slug]) }}" class="mega-nav__sub-link">{{ $subcategory->name }}</a>
              @endforeach
            </div>
          @endforeach
        </div>
      </li>
      <li class="mega-nav__item mega-nav__item--end"><a href="{{ route('products.index', ['deals' => 1]) }}" class="mega-nav__link mega-nav__link--deals @if ($onDeals) active @endif" @if ($onDeals) aria-current="page" @endif>Deals</a></li>
    </ul>
  </div>
</nav>
