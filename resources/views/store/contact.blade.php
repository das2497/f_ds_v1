@php
    use App\Services\Seo\StructuredData;

    $topicIcons = ['order' => 'bi-truck', 'return' => 'bi-arrow-counterclockwise', 'product' => 'bi-tag', 'account' => 'bi-person', 'other' => 'bi-chat-dots'];
    $storeName = config('store.name');
    $supportEmail = config('store.contact.email');
    $supportPhone = config('store.contact.phone');
    $pageUrl = route('contact');
    $contactSchema = [
        [...StructuredData::policyPage('Contact Us', $pageUrl), '@type' => 'ContactPage'],
        StructuredData::breadcrumbs([
            ['name' => 'Home', 'url' => route('home')],
            ['name' => 'Contact Us', 'url' => $pageUrl],
        ]),
    ];
@endphp

<x-store-layout
    title="Contact Us"
    :description="'Questions about an order, a return or a product? Send '.$storeName.' a message and our support team will reply by email.'"
    :canonical="$pageUrl"
    :schema="$contactSchema">

<main class="container py-4">

  <nav aria-label="Breadcrumb" class="mb-3">
    <ol class="breadcrumb small mb-0">
      <li class="breadcrumb-item"><a href="{{ route('home') }}" class="text-muted-slate text-decoration-none">Home</a></li>
      <li class="breadcrumb-item active" aria-current="page">Contact Us</li>
    </ol>
  </nav>

  <div class="text-center mb-4">
    <h1 class="h2 mb-2">How can we help?</h1>
    <p class="text-muted-slate mb-0">Find a quick answer below, or send us a message and we'll reply by email.</p>
  </div>

  <nav class="row g-2 g-md-3 mb-4" aria-label="Quick help">
    @foreach ([
        ['url' => route('account.orders'), 'icon' => 'bi-box-seam', 'label' => 'My orders', 'hint' => 'Track or cancel an order'],
        ['url' => route('policies.shipping-refund').'#rates', 'icon' => 'bi-truck', 'label' => 'Shipping', 'hint' => 'Rates and delivery times'],
        ['url' => route('policies.shipping-refund').'#returns', 'icon' => 'bi-arrow-counterclockwise', 'label' => 'Returns', 'hint' => 'How returns and refunds work'],
    ] as $link)
      <div class="col-4">
        <a href="{{ $link['url'] }}" class="card-surface d-flex flex-column flex-md-row align-items-center gap-2 gap-md-3 p-3 h-100 text-center text-md-start text-decoration-none">
          <i class="bi {{ $link['icon'] }} text-accent fs-4" aria-hidden="true"></i>
          <span>
            <span class="d-block fw-semibold text-dark">{{ $link['label'] }}</span>
            <span class="d-none d-md-block small text-muted-slate">{{ $link['hint'] }}</span>
          </span>
        </a>
      </div>
    @endforeach
  </nav>

  <div class="row g-4">
    <div class="col-lg-7">
      @if (session('status'))
        <div class="card-surface p-4 p-md-5 text-center" role="status">
          <i class="bi bi-check-circle-fill text-success display-4" aria-hidden="true"></i>
          <h2 class="h4 mt-3">Message sent</h2>
          <p class="text-muted-slate">{{ session('status') }}</p>
          <div class="d-flex flex-wrap justify-content-center gap-2 mt-4">
            <a href="{{ route('products.index') }}" class="btn btn-accent">Continue Shopping</a>
            <a href="{{ route('contact') }}" class="btn btn-link">Send another message</a>
          </div>
        </div>
      @else
      <form method="POST" action="{{ route('contact.store') }}" class="card-surface p-3 p-md-4" id="contactForm">
        @csrf
        <h2 class="h5 mb-3">Send us a message</h2>

        @if ($errors->any())
          <div class="alert alert-danger small" role="alert">Your message wasn't sent yet. Please check the fields marked in red.</div>
        @endif

        <fieldset class="mb-4">
          <legend class="form-label small fs-6">What is it about?</legend>
          <div class="d-flex flex-wrap gap-2">
            @foreach ($topics as $value => $label)
              <div>
                <input type="radio" class="btn-check" name="topic" id="topic-{{ $value }}" value="{{ $value }}" @checked(old('topic') === $value) required>
                <label for="topic-{{ $value }}" class="btn btn-outline-primary btn-pill" style="--bs-btn-color:var(--color-text);--bs-btn-border-color:var(--color-border);--bs-btn-hover-color:var(--color-accent);--bs-btn-hover-bg:transparent;--bs-btn-hover-border-color:var(--color-accent);--bs-btn-active-bg:var(--color-accent);--bs-btn-active-border-color:var(--color-accent)">
                  <i class="bi {{ $topicIcons[$value] }} me-1" aria-hidden="true"></i>{{ $label }}
                </label>
              </div>
            @endforeach
          </div>
          @error('topic')
            <div class="text-danger small mt-2">Please choose a topic.</div>
          @enderror
        </fieldset>

        {{-- Always shown without JavaScript; the script below hides it for topics that aren't about an order. --}}
        <div class="mb-3" id="orderNumberField">
          <label for="order_number" class="form-label small">Order number <span class="text-muted-slate">(optional)</span></label>
          <input id="order_number" type="text" name="order_number" value="{{ old('order_number') }}" class="form-control @error('order_number') is-invalid @enderror" maxlength="50" autocomplete="off" aria-describedby="orderNumberHelp" @if ($recentOrders->isNotEmpty()) list="recentOrders" @endif>
          @error('order_number')
            <div class="invalid-feedback">{{ $message }}</div>
          @enderror
          <div id="orderNumberHelp" class="form-text">{{ $recentOrders->isNotEmpty() ? 'Click the field to pick one of your recent orders.' : "It's in your order confirmation email." }}</div>
          @if ($recentOrders->isNotEmpty())
            <datalist id="recentOrders">
              @foreach ($recentOrders as $order)
                <option value="{{ $order->order_number }}">{{ $order->created_at->format('M j, Y') }}</option>
              @endforeach
            </datalist>
          @endif
        </div>

        <div class="mb-3">
          <label for="message" class="form-label small">Your message</label>
          <textarea id="message" name="message" rows="5" class="form-control @error('message') is-invalid @enderror" minlength="10" maxlength="5000" placeholder="Tell us what happened and how we can help." required>{{ old('message') }}</textarea>
          @error('message')
            <div class="invalid-feedback">{{ $message }}</div>
          @enderror
        </div>

        <div class="row g-3">
          <div class="col-md-6">
            <label for="name" class="form-label small">Your name</label>
            <input id="name" type="text" name="name" value="{{ old('name', auth()->user()?->name) }}" class="form-control @error('name') is-invalid @enderror" maxlength="100" required autocomplete="name">
            @error('name')
              <div class="invalid-feedback">{{ $message }}</div>
            @enderror
          </div>
          <div class="col-md-6">
            <label for="email" class="form-label small">Email address</label>
            <input id="email" type="email" name="email" value="{{ old('email', auth()->user()?->email) }}" class="form-control @error('email') is-invalid @enderror" maxlength="255" placeholder="you@example.com" required autocomplete="email" aria-describedby="emailHelp">
            @error('email')
              <div class="invalid-feedback">{{ $message }}</div>
            @enderror
            <div id="emailHelp" class="form-text">We'll send our reply here.</div>
          </div>
        </div>

        <div class="visually-hidden" aria-hidden="true">
          <label for="website">Leave this empty</label>
          <input id="website" type="text" name="website" tabindex="-1" autocomplete="off">
        </div>

        <button type="submit" class="btn btn-accent btn-lg w-100 mt-4">Send Message</button>
      </form>
      @endif
    </div>

    <aside class="col-lg-5" aria-labelledby="contact-faq">
      <div class="card-surface p-3 p-md-4 mb-3">
        <h2 id="contact-faq" class="h5 mb-3">Common questions</h2>
        <div class="pdp-accordion">
          <details>
            <summary><i class="bi bi-geo-alt" aria-hidden="true"></i><h3 class="fs-6 mb-0">Where is my order?</h3></summary>
            <div class="pdp-accordion__body">
              <p>We email you a tracking link once your order ships. You can also follow it from <a href="{{ route('account.orders') }}" class="text-accent">your orders</a>.</p>
            </div>
          </details>
          <details>
            <summary><i class="bi bi-x-circle" aria-hidden="true"></i><h3 class="fs-6 mb-0">Can I cancel my order?</h3></summary>
            <div class="pdp-accordion__body">
              <p>Yes, for a full refund, within 2 hours of your payment. Open the order in <a href="{{ route('account.orders') }}" class="text-accent">your orders</a> and choose "Cancel this Order". After that, it goes to our fulfillment partners and can't be cancelled.</p>
            </div>
          </details>
          <details>
            <summary><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i><h3 class="fs-6 mb-0">How do I return something?</h3></summary>
            <div class="pdp-accordion__body">
              <p>Send us a message within {{ config('store.return_window_days') }} days of delivery and we'll send you return instructions. Some items, such as made-to-order ones, can only be returned if they arrive damaged or defective. <a href="{{ route('policies.shipping-refund') }}#returns" class="text-accent">Returns policy</a></p>
            </div>
          </details>
          <details>
            <summary><i class="bi bi-camera" aria-hidden="true"></i><h3 class="fs-6 mb-0">My item arrived damaged</h3></summary>
            <div class="pdp-accordion__body">
              <p>Email photos of the item and its packaging to <a href="mailto:{{ $supportEmail }}" class="text-accent">{{ $supportEmail }}</a> within 7 days of delivery, with your order number.</p>
            </div>
          </details>
        </div>
      </div>

      <div class="card-surface p-3 p-md-4">
        <h2 class="h6 mb-2">Prefer to contact us directly?</h2>
        <p class="small mb-0">
          <i class="bi bi-envelope text-accent me-2" aria-hidden="true"></i><a href="mailto:{{ $supportEmail }}" class="text-accent">{{ $supportEmail }}</a>
        </p>
        @if ($supportPhone)
          <p class="small mt-2 mb-0">
            <i class="bi bi-telephone text-accent me-2" aria-hidden="true"></i><a href="tel:{{ preg_replace('/[^\d+]/', '', $supportPhone) }}" class="text-accent">{{ $supportPhone }}</a>
          </p>
        @endif
      </div>
    </aside>
  </div>
</main>

<script>
  (function () {
    var form = document.getElementById('contactForm');
    if (!form) { return; }

    var orderField = document.getElementById('orderNumberField');
    var orderInput = document.getElementById('order_number');
    var message = document.getElementById('message');
    var button = form.querySelector('button[type="submit"]');
    var buttonText = button.textContent;
    var placeholders = {
      order: 'For example: my tracking has not moved for a week.',
      return: 'Tell us which item you want to return, and why.',
      product: 'Tell us which product you are asking about, and what you would like to know.',
      account: 'For example: I can\'t sign in to my account.'
    };
    var defaultPlaceholder = message.placeholder;

    function refresh() {
      var topic = (form.querySelector('[name="topic"]:checked') || {}).value;
      var isAboutOrder = topic === 'order' || topic === 'return';

      orderField.hidden = !isAboutOrder;
      orderInput.disabled = !isAboutOrder;
      message.placeholder = placeholders[topic] || defaultPlaceholder;
    }

    form.addEventListener('change', refresh);
    form.addEventListener('submit', function () {
      button.disabled = true;
      button.textContent = 'Sending…';
    });
    // The browser's Back button can bring the page back as it was left.
    window.addEventListener('pageshow', function () {
      button.disabled = false;
      button.textContent = buttonText;
      refresh();
    });

    refresh();
    var invalid = form.querySelector('.is-invalid');
    if (invalid) { invalid.focus(); }
  })();
</script>

</x-store-layout>
