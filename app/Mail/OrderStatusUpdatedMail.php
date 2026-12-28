<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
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
        $subject = $this->trackingUpdated
            ? "ProtoKeyLabs Tracking Update — Order {$this->order->order_number}"
            : "ProtoKeyLabs Order " . ucfirst($this->order->status) . " — {$this->order->order_number}";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order-status-updated',
        );
    }
}
