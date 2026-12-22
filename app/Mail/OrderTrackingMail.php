<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\VendorShipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderTrackingMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order, public VendorShipment $shipment) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Order #{$this->order->order_number} has shipped — here's your tracking",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.order-tracking');
    }
}
