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

class OrderStatusUpdatedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public Order $order;
    public string $headline;
    public ?string $statusNote;
    public ?string $previousStatus;
    public bool $trackingUpdated;

    public function __construct(
        Order $order,
        string $headline = 'Order Status Updated',
        ?string $statusNote = null,
        ?string $previousStatus = null,
        bool $trackingUpdated = false
    ) {
        $this->order = $order->loadMissing('items');
        $this->headline = $headline;
        $this->statusNote = $statusNote ? trim($statusNote) : null;
        $this->previousStatus = $previousStatus;
        $this->trackingUpdated = $trackingUpdated;
    }

    public function envelope(): Envelope
    {
        $fromAddress = (string) config('mail.orders_from.address', 'order@protokeylabs.com');
        $fromName = (string) config('mail.orders_from.name', 'ProtoKeyLabs Orders');
        $replyToAddress = (string) config('mail.support_reply_to', 'protokeylabs@gmail.com');
        $replyToName = (string) config('mail.from.name', 'ProtoKeyLabs');

        $subject = $this->trackingUpdated
            ? "ProtoKeyLabs Tracking Update — Order {$this->order->order_number}"
            : "ProtoKeyLabs Order " . ucfirst($this->order->status) . " — {$this->order->order_number}";

        return new Envelope(
            from: new Address($fromAddress, $fromName),
            replyTo: [new Address($replyToAddress, $replyToName)],
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order-status-updated',
        );
    }
}
