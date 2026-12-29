<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderConfirmationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public Order $order;

    public function __construct(Order $order)
    {
        $this->order = $order->loadMissing('items');
    }

    public function envelope(): Envelope
    {
        $fromAddress = (string) config('mail.orders_from.address', 'order@protokeylabs.com');
        $fromName = (string) config('mail.orders_from.name', 'ProtoKeyLabs Orders');
        $replyToAddress = (string) config('mail.support_reply_to', 'protokeylabs@gmail.com');
        $replyToName = (string) config('mail.from.name', 'ProtoKeyLabs');

        return new Envelope(
            from: new Address($fromAddress, $fromName),
            replyTo: [new Address($replyToAddress, $replyToName)],
            subject: "ProtoKeyLabs Order Confirmed — {$this->order->order_number}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order-confirmation',
        );
    }
}
