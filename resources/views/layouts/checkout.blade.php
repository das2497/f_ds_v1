@php
    $steps = [
        'cart' => 'Cart',
        'shipping' => 'Shipping',
        'payment' => 'Payment',
        'confirmation' => 'Confirmation',
    ];

    $stepOrder = array_keys($steps);
    $currentIndex = array_search($step, $stepOrder, true) ?: 0;
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    {{-- Checkout URLs are per-order and private: never index or follow them. --}}
    @include('partials.seo-head', ['robots' => 'noindex, nofollow', 'schema' => []])
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('partials.marketing-pixels')
</head>
<body class="storefront">

<header class="site-header py-3">
  <div class="container d-flex justify-content-between align-items-center">
    <a class="navbar-brand" href="{{ route('home') }}" aria-label="{{ config('store.name') }} — back to home">
      <img src="{{ asset('images/logo.jpeg') }}" alt="{{ config('store.name') }}" width="120" height="40">
    </a>
    <div class="small text-muted-slate"><i class="bi bi-lock-fill text-success me-1" aria-hidden="true"></i> Secure Checkout</div>
  </div>
</header>

<main class="container py-4">

  @if ($heading)
    <h1 class="visually-hidden">{{ $heading }}</h1>
  @endif

  <nav aria-label="Checkout progress" class="mb-4">
    <ol class="checkout-steps list-unstyled mb-0">
      @foreach ($steps as $key => $label)
        @php
          $index = array_search($key, $stepOrder, true);
          $isComplete = $index < $currentIndex;
          $isCurrent = $key === $step;
        @endphp
        <li class="checkout-steps__item @if ($isComplete) is-complete @elseif ($isCurrent) is-current @endif"
            @if ($isCurrent) aria-current="step" @endif>
          <span class="checkout-steps__dot" aria-hidden="true">
            @if ($isComplete)<i class="bi bi-check-lg"></i>@else{{ $index + 1 }}@endif
          </span>
          @if ($key === 'cart' && $isComplete && $step !== 'confirmation')
            <a href="{{ route('cart.index') }}" class="checkout-steps__label">{{ $label }}</a>
          @else
            <span class="checkout-steps__label">{{ $label }}</span>
          @endif
          @if ($isComplete)<span class="visually-hidden">(completed)</span>@endif
          @if ($isCurrent)<span class="visually-hidden">(current step)</span>@endif
        </li>
      @endforeach
    </ol>
  </nav>

  {{ $slot }}
</main>

<footer class="site-footer pt-5 pb-4 mt-5">
  <div class="container text-center small text-muted-slate">
    &copy; {{ date('Y') }} {{ config('store.name') }}. All rights reserved. &nbsp;|&nbsp;
    <i class="bi bi-shield-check me-1" aria-hidden="true"></i>Secure Payments via Stripe
  </div>
</footer>

</body>
</html>
