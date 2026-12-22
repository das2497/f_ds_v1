<ul class="checkout-items list-unstyled">
    @foreach ($cart->items as $item)
        @php
            $product = $item->variant->product;
            $compareAt = $item->compareAtUnitPrice();
        @endphp
        <li class="checkout-item">
            <span class="checkout-item__image">
                @if (! empty($product->images[0]))
                    <img src="{{ $product->images[0] }}" alt="" loading="lazy" decoding="async">
                @else
                    <span class="ph-icon-wrap"><i class="bi bi-box-seam" aria-hidden="true"></i></span>
                @endif
                <span class="checkout-item__qty" aria-label="Quantity {{ $item->quantity }}">{{ $item->quantity }}</span>
            </span>
            <span class="checkout-item__info">
                <span class="checkout-item__title">{{ $product->title }}</span>
                @if ($item->variant->option_label && $item->variant->option_label !== 'Default')
                    <span class="checkout-item__variant">{{ $item->variant->option_label }}</span>
                @endif
                @if ($item->design_data)
                    <span class="checkout-item__variant"><i class="bi bi-brush" aria-hidden="true"></i> Your custom design</span>
                @endif
            </span>
            <span class="checkout-item__price">
                ${{ number_format($item->lineTotal(), 2) }}
                @if ($compareAt)
                    <s class="d-block small text-muted-slate fw-normal"><span class="visually-hidden">Regular price:</span>${{ number_format($compareAt * $item->quantity, 2) }}</s>
                @endif
            </span>
        </li>
    @endforeach
</ul>
