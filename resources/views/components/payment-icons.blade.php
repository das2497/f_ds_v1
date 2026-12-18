@inject('paymentMethods', 'App\Services\Payment\StripePaymentMethodsService')
@php
    // Only methods switched on in Stripe. Each wordmark is
    // [label, text, text width, background, text color].
    $wordmarks = [
        'google_pay' => ['Google Pay', 'G Pay', 30, '#fff', '#3C4043'],
        'link' => ['Link', 'link', 22, '#00D66F', '#011E0F'],
        'paypal' => ['PayPal', 'PayPal', 32, '#fff', '#003087'],
        'amazon_pay' => ['Amazon Pay', 'amazon', 32, '#232F3E', '#FF9900'],
        'klarna' => ['Klarna', 'Klarna', 32, '#FFA8CD', '#0B051D'],
        'affirm' => ['Affirm', 'affirm', 30, '#fff', '#4A4AF4'],
        'afterpay_clearpay' => ['Afterpay', 'afterpay', 33, '#B2FCE4', '#000'],
        'cashapp' => ['Cash App Pay', 'Cash App', 33, '#00D632', '#fff'],
    ];
    $activeMethods = $paymentMethods->active();
@endphp
{{-- Inline SVG so the icons stay sharp at any size and need no extra requests. --}}
@if ($activeMethods)
  <span {{ $attributes->class('payment-icons') }}>
    @foreach ($activeMethods as $method)
      @if ($method === 'card')
        <svg viewBox="0 0 40 24" role="img" aria-label="Visa">
          <rect x=".5" y=".5" width="39" height="23" rx="3.5" fill="#fff" stroke="#E2E8F0"/>
          <text x="20" y="16.6" text-anchor="middle" textLength="28" lengthAdjust="spacingAndGlyphs" font-family="Arial, Helvetica, sans-serif" font-size="13" font-weight="900" font-style="italic" fill="#1434CB">VISA</text>
        </svg>
        <svg viewBox="0 0 40 24" role="img" aria-label="Mastercard">
          <rect x=".5" y=".5" width="39" height="23" rx="3.5" fill="#fff" stroke="#E2E8F0"/>
          <circle cx="15.5" cy="12" r="7" fill="#EB001B"/>
          <circle cx="24.5" cy="12" r="7" fill="#F79E1B"/>
          <path d="M20 6.64a7 7 0 0 1 0 10.72a7 7 0 0 1 0-10.72z" fill="#FF5F00"/>
        </svg>
        <svg viewBox="0 0 40 24" role="img" aria-label="American Express">
          <rect width="40" height="24" rx="4" fill="#006FCF"/>
          <text x="20" y="16" text-anchor="middle" textLength="32" lengthAdjust="spacingAndGlyphs" font-family="Arial, Helvetica, sans-serif" font-size="11" font-weight="900" fill="#fff">AMEX</text>
        </svg>
      @elseif ($method === 'apple_pay')
        <svg viewBox="0 0 40 24" role="img" aria-label="Apple Pay">
          <rect x=".5" y=".5" width="39" height="23" rx="3.5" fill="#fff" stroke="#E2E8F0"/>
          <path transform="translate(5 6) scale(.68)" d="M11.182.008C11.148-.03 9.923.023 8.857 1.18c-1.066 1.156-.902 2.482-.878 2.516s1.52.087 2.475-1.258.762-2.391.728-2.43m3.314 11.733c-.048-.096-2.325-1.234-2.113-3.422s1.675-2.789 1.698-2.854-.597-.79-1.254-1.157a3.7 3.7 0 0 0-1.563-.434c-.108-.003-.483-.095-1.254.116-.508.139-1.653.589-1.968.607-.316.018-1.256-.522-2.267-.665-.647-.125-1.333.131-1.824.328-.49.196-1.422.754-2.074 2.237-.652 1.482-.311 3.83-.067 4.56s.625 1.924 1.273 2.796c.576.984 1.34 1.667 1.659 1.899s1.219.386 1.843.067c.502-.308 1.408-.485 1.766-.472.357.013 1.061.154 1.782.539.571.197 1.111.115 1.652-.105.541-.221 1.324-1.059 2.238-2.758q.52-1.185.473-1.282" fill="#000"/>
          <text x="17.5" y="16" textLength="17.5" lengthAdjust="spacingAndGlyphs" font-family="Arial, Helvetica, sans-serif" font-size="11" font-weight="600" fill="#000">Pay</text>
        </svg>
      @elseif (isset($wordmarks[$method]))
        @php [$label, $text, $width, $background, $color] = $wordmarks[$method]; @endphp
        <svg viewBox="0 0 40 24" role="img" aria-label="{{ $label }}">
          <rect x=".5" y=".5" width="39" height="23" rx="3.5" fill="{{ $background }}" stroke="{{ $background === '#fff' ? '#E2E8F0' : $background }}"/>
          <text x="20" y="15.5" text-anchor="middle" textLength="{{ $width }}" lengthAdjust="spacingAndGlyphs" font-family="Arial, Helvetica, sans-serif" font-size="10" font-weight="700" fill="{{ $color }}">{{ $text }}</text>
        </svg>
      @endif
    @endforeach
  </span>
@endif
