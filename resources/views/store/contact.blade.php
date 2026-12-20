@php
    use App\Services\Seo\StructuredData;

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

  <h1 class="h3 mb-1">Contact Us</h1>
  <p class="text-muted-slate mb-4">Send us a message and we'll reply by email.</p>

  <div class="row g-4">
    <div class="col-lg-8">
      @if (session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
      @endif

      <form method="POST" action="{{ route('contact.store') }}" class="card-surface p-4">
        @csrf
        <div class="row g-3">
          <div class="col-md-6">
            <label for="name" class="form-label small">Your Name</label>
            <input id="name" type="text" name="name" value="{{ old('name', auth()->user()?->name) }}" class="form-control @error('name') is-invalid @enderror" maxlength="100" required autocomplete="name">
            @error('name')
              <div class="invalid-feedback">{{ $message }}</div>
            @enderror
          </div>
          <div class="col-md-6">
            <label for="email" class="form-label small">Email Address</label>
            <input id="email" type="email" name="email" value="{{ old('email', auth()->user()?->email) }}" class="form-control @error('email') is-invalid @enderror" maxlength="255" required autocomplete="email">
            @error('email')
              <div class="invalid-feedback">{{ $message }}</div>
            @enderror
          </div>
          <div class="col-md-6">
            <label for="topic" class="form-label small">What is it about?</label>
            <select id="topic" name="topic" class="form-select @error('topic') is-invalid @enderror" required>
              <option value="">Choose a topic</option>
              @foreach ($topics as $value => $label)
                <option value="{{ $value }}" @selected(old('topic') === $value)>{{ $label }}</option>
              @endforeach
            </select>
            @error('topic')
              <div class="invalid-feedback">{{ $message }}</div>
            @enderror
          </div>
          <div class="col-md-6">
            <label for="order_number" class="form-label small">Order Number (optional)</label>
            <input id="order_number" type="text" name="order_number" value="{{ old('order_number') }}" class="form-control @error('order_number') is-invalid @enderror" maxlength="50" autocomplete="off">
            @error('order_number')
              <div class="invalid-feedback">{{ $message }}</div>
            @enderror
          </div>
          <div class="col-12">
            <label for="message" class="form-label small">Message</label>
            <textarea id="message" name="message" rows="6" class="form-control @error('message') is-invalid @enderror" minlength="10" maxlength="5000" required>{{ old('message') }}</textarea>
            @error('message')
              <div class="invalid-feedback">{{ $message }}</div>
            @enderror
          </div>
        </div>

        <div class="visually-hidden" aria-hidden="true">
          <label for="website">Leave this empty</label>
          <input id="website" type="text" name="website" tabindex="-1" autocomplete="off">
        </div>

        <button type="submit" class="btn btn-accent mt-4">Send Message</button>
      </form>
    </div>

    <aside class="col-lg-4" aria-label="Other ways to get help">
      <div class="card-surface p-4 mb-3">
        <h2 class="h6 mb-3">Contact details</h2>
        <p class="small mb-0">
          <i class="bi bi-envelope text-accent me-2" aria-hidden="true"></i><a href="mailto:{{ $supportEmail }}" class="text-accent">{{ $supportEmail }}</a>
        </p>
        @if ($supportPhone)
          <p class="small mt-2 mb-0">
            <i class="bi bi-telephone text-accent me-2" aria-hidden="true"></i><a href="tel:{{ preg_replace('/[^\d+]/', '', $supportPhone) }}" class="text-accent">{{ $supportPhone }}</a>
          </p>
        @endif
      </div>
      <div class="card-surface p-4">
        <h2 class="h6 mb-3">Quick answers</h2>
        <ul class="list-unstyled small mb-0">
          <li class="mb-2"><a href="{{ route('account.orders') }}" class="text-accent">Track or cancel an order</a></li>
          <li class="mb-2"><a href="{{ route('policies.shipping-refund') }}#rates" class="text-accent">Shipping rates and delivery times</a></li>
          <li><a href="{{ route('policies.shipping-refund') }}#returns" class="text-accent">Returns and refunds</a></li>
        </ul>
      </div>
    </aside>
  </div>
</main>

</x-store-layout>
