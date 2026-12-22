<x-emails.layout>
    <h2 style="margin:0 0 8px;color:#111827;">Your order has shipped</h2>
    <p style="color:#64748B;font-size:14px;">Hi {{ $order->shipping_name }}, items from order <strong>#{{ $order->order_number }}</strong> are on their way.</p>
    <p style="color:#64748B;font-size:14px;">
        Tracking number: <strong>{{ $shipment->tracking_number }}</strong>
        @if ($shipment->carrier)
            <br>Carrier: {{ $shipment->carrier }}
        @endif
    </p>
    @php($packageItems = $shipment->orderItems())
    @if ($packageItems->isNotEmpty())
        <p style="color:#64748B;font-size:14px;margin-bottom:4px;">In this package:</p>
        <ul style="color:#64748B;font-size:14px;margin-top:0;">
            @foreach ($packageItems as $item)
                <li>{{ $item->product_title }}@if ($item->variant_option_label) ({{ $item->variant_option_label }})@endif &times; {{ $item->quantity }}</li>
            @endforeach
        </ul>
    @endif
    <p style="margin:16px 0;">
        <a href="{{ $shipment->trackingLink() }}" style="display:inline-block;background:#2563EB;color:#ffffff;padding:10px 18px;border-radius:999px;text-decoration:none;font-size:14px;">Track Package</a>
    </p>
    @if ($order->expectedPackageCount() > 1)
        <p style="color:#64748B;font-size:13px;">Your order ships in more than one package. Each one gets its own tracking email.</p>
    @endif
    <p style="color:#64748B;font-size:13px;">Tracking can take a day or two to show the first scan after a label is created.</p>
</x-emails.layout>
