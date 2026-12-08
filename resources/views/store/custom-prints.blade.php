@php
    $storeName = config('store.name');
@endphp
<x-store-layout
    title="Custom Prints"
    :description="'Design your own custom printed products at '.$storeName.'. Add your own text or artwork and we print and ship it.'"
    :canonical="route('custom-prints.index')">

<main class="container py-4">

  <nav aria-label="Breadcrumb" class="mb-3">
    <ol class="breadcrumb small mb-0">
      <li class="breadcrumb-item"><a href="{{ route('home') }}" class="text-muted-slate text-decoration-none">Home</a></li>
      <li class="breadcrumb-item active" aria-current="page">Custom Prints</li>
    </ol>
  </nav>

  <div class="mb-4">
    <h1 class="h3 mb-1"><i class="bi bi-brush me-2"></i>Custom Prints</h1>
    <p class="text-muted-slate mb-0">
      Pick a product below, add your own text or artwork, and we'll print and ship it just for you.
      @if ($products->total() > 0)
        {{ $products->total() }} {{ Str::plural('product', $products->total()) }} available to customize.
      @endif
    </p>
  </div>

  @if ($products->isEmpty())
    <div class="card-surface p-5 text-center">
      <i class="bi bi-brush fs-2 mb-3 d-block text-muted-slate" aria-hidden="true"></i>
      <h2 class="h5 mb-2">No customizable products yet</h2>
      <p class="text-muted-slate small mb-3">Check back soon — we're adding more products you can design yourself.</p>
      <a href="{{ route('products.index') }}" class="btn btn-outline-secondary btn-sm">Browse all products</a>
    </div>
  @else
    <div class="products-grid">
      @foreach ($products as $product)
        <x-product-card :product="$product" :eager="$loop->index < 3" />
      @endforeach
    </div>

    @if ($products->hasPages())
      <nav class="mt-5" aria-label="Custom print listing pages">{{ $products->links() }}</nav>
    @endif
  @endif
</main>

</x-store-layout>
