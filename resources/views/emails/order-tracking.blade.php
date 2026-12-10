<x-emails.layout>
    <h2 style="margin:0 0 8px;color:#111827;">Your order has shipped</h2>
    <p style="color:#64748B;font-size:14px;">Hi {{ $order->shipping_name }}, items from order <strong>#{{ $order->order_number }}</strong> are on their way.</p>
    <p style="color:#64748B;font-size:14px;">
        Tracking number: <strong>{{ $vendorOrder->tracking_number }}</strong>
        @if ($vendorOrder->carrier)
            <br>Carrier: {{ $vendorOrder->carrier }}
        @endif
    </p>
    <p style="margin:16px 0;">
        <a href="{{ $vendorOrder->trackingLink() }}" style="display:inline-block;background:#2563EB;color:#ffffff;padding:10px 18px;border-radius:999px;text-decoration:none;font-size:14px;">Track Package</a>
    </p>
    <p style="color:#64748B;font-size:13px;">Tracking can take a day or two to show the first scan after a label is created.</p>
</x-emails.layout>
